<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Rag;

use GeoOptimizer\Core\Config\GeoConfig;
use GeoOptimizer\Core\Content\FlatTextFormatter;
use GeoOptimizer\Core\Contract\ProviderInterface;

final class RagGenerator
{
    private PromptLoader $promptLoader;

    public function __construct(
        private readonly ProviderInterface $provider,
        ?PromptLoader $promptLoader = null
    ) {
        $this->promptLoader = $promptLoader ?? new PromptLoader();
    }

    /**
     * @param array<string, mixed> $target
     * @return array{
     *     response: array<string, mixed>,
     *     debug: array<string, mixed>,
     *     duration_seconds: float
     * }
     */
    public function generate(
        array $target,
        GeoConfig $config,
        ?callable $freshDocumentResolver = null
    ): array {
        $startedAt      = microtime(true);
        $targetMarkdown = trim((string) ($target['markdown'] ?? ''));

        if ($targetMarkdown === '') {
            throw new \RuntimeException('Le contenu de la page est vide. Impossible de générer une analyse.');
        }

        $title     = FlatTextFormatter::stripHtmlPlain((string) ($target['title'] ?? ''));
        $brand     = FlatTextFormatter::stripHtmlPlain((string) ($target['brand'] ?? ''));
        $url       = (string) ($target['url'] ?? '');
        $filterUrl = (string) ($target['filter_url'] ?? $url);
        $language  = (string) ($target['language'] ?? 'fr');
        $entityKey = (string) ($target['entity_key'] ?? '');

        $summaryPrompt = $this->promptLoader->render('summary', [
            'title'    => $title,
            'raw_text' => mb_substr($targetMarkdown, 0, 15000),
        ]);

        $targetSummary = trim((string) $this->provider->converse(
            $summaryPrompt,
            ['maxTokens' => 400, 'temperature' => 0.0]
        ));

        if ($targetSummary === '') {
            throw new \RuntimeException('Le modèle ne peut pas générer de résumé dense pour le texte fourni.');
        }

        $passages        = $this->provider->retrieve($filterUrl, $language, $targetSummary, 3);
        $extendedContext = $this->buildExtendedContext($passages, $entityKey, $config->siteNamespace, $freshDocumentResolver);

        $customInstruction = trim((string) ($target['custom_instruction'] ?? ''));
        $instructionBlock  = $customInstruction !== ''
            ? "CONSIGNE SPÉCIFIQUE DU RÉDACTEUR :\n" . $customInstruction
            : '';

        $mainPrompt = $this->promptLoader->render('main', [
            'style'             => $config->style !== '' ? $config->style : 'ton clair, professionnel et synthétique',
            'global_guidelines' => $config->globalGuidelines,
            'faq_count'         => max(1, $config->faqCount),
            'brand'             => $brand,
            'title'             => $title,
            'url'               => $url,
            'instruction_block' => $instructionBlock,
            'content'           => $targetMarkdown,
            'extended_context'  => $extendedContext,
        ]);

        $response = $this->provider->converse(
            $mainPrompt,
            ['maxTokens' => 1800, 'temperature' => 0.0],
            '',
            true
        );

        if (!is_array($response) || empty($response)) {
            throw new \RuntimeException('Réponse JSON invalide retournée par le modèle.');
        }

        return [
            'response'         => $response,
            'debug'            => [
                'model'          => $config->model,
                'summary_prompt' => $summaryPrompt,
                'summary_output' => $targetSummary,
                'passages_count' => count($passages),
                'main_prompt'    => $mainPrompt,
            ],
            'duration_seconds' => microtime(true) - $startedAt,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $passages
     */
    private function buildExtendedContext(
        array $passages,
        string $currentEntityKey,
        string $currentSiteNamespace,
        ?callable $freshDocumentResolver
    ): string {
        if (empty($passages)) {
            return '';
        }

        $extendedContext = "\n=== PAGES PROCHES ===\n\n";
        $seenKeys        = [];

        if ($currentEntityKey !== '') {
            $seenKeys[$currentSiteNamespace . '|' . $currentEntityKey] = true;
        }

        foreach ($passages as $passage) {
            if ($freshDocumentResolver !== null) {
                $resolved = $freshDocumentResolver($passage);
                if (is_array($resolved)) {
                    $resolvedKey = (string) ($resolved['entity_key'] ?? ($passage['entity_key'] ?? ''));
                    $dedupToken  = $currentSiteNamespace . '|' . $resolvedKey;

                    if ($resolvedKey !== '' && isset($seenKeys[$dedupToken])) {
                        continue;
                    }
                    if ($resolvedKey !== '') {
                        $seenKeys[$dedupToken] = true;
                    }

                    $relMarkdown = trim((string) ($resolved['markdown'] ?? ''));
                    if ($relMarkdown !== '') {
                        $relMarkdown = self::truncateAtLineBoundary($relMarkdown, 25000);
                        $relTitle    = FlatTextFormatter::stripHtmlPlain((string) ($resolved['title'] ?? ''));
                        $relUrl      = (string) ($resolved['url'] ?? '');

                        $extendedContext .= "Source: {$relTitle} ({$relUrl})\n\n{$relMarkdown}\n\n---\n\n";
                        continue;
                    }
                }
            }

            $passageEntity = (string) ($passage['entity_key'] ?? '');
            $passageNs     = (string) ($passage['site_namespace'] ?? '');
            if ($passageEntity !== '') {
                $token = $passageNs . '|' . $passageEntity;
                if (isset($seenKeys[$token])) {
                    continue;
                }
                $seenKeys[$token] = true;
            }

            $fallbackText = trim((string) ($passage['text'] ?? ''));
            if ($fallbackText !== '') {
                $fallbackTitle    = (string) ($passage['title'] ?? 'Source liée');
                $fallbackUrl      = (string) ($passage['url'] ?? '');
                $extendedContext .= "Source: {$fallbackTitle} ({$fallbackUrl})\n\n{$fallbackText}\n\n---\n\n";
            }
        }

        return $extendedContext;
    }

    private static function truncateAtLineBoundary(string $markdown, int $maxChars): string
    {
        if (mb_strlen($markdown) <= $maxChars) {
            return $markdown;
        }

        $truncated   = mb_substr($markdown, 0, $maxChars);
        $lastNewline = mb_strrpos($truncated, "\n");

        if ($lastNewline !== false) {
            return mb_substr($truncated, 0, $lastNewline);
        }

        return $truncated;
    }
}
