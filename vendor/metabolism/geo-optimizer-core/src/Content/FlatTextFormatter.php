<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Content;

/**
 * Formatage agnostique des documents texte plats destinés aux bases vectorielles (RAG / Embeddings),
 * indépendant du fournisseur cloud (AWS Bedrock, Azure AI Search, OpenAI Vector Store, etc.).
 */
final class FlatTextFormatter
{
    private const ACCENT_MAP = [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
        'Ç' => 'C', 'ç' => 'c', 'Ć' => 'C', 'ć' => 'c', 'Č' => 'C', 'č' => 'c',
        'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ē' => 'E', 'Ė' => 'E', 'Ę' => 'E',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ė' => 'e', 'ę' => 'e',
        'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ñ' => 'N', 'ñ' => 'n', 'Ń' => 'N', 'ń' => 'n',
        'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O', 'Œ' => 'OE',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ý' => 'Y', 'Ÿ' => 'Y', 'ý' => 'y', 'ÿ' => 'y',
        'Š' => 'S', 'š' => 's', 'Ž' => 'Z', 'ž' => 'z', 'ß' => 'ss',
    ];

    /**
     * Nettoie une chaîne HTML en texte brut sur une seule ligne (sans balises ni entités HTML).
     */
    public static function stripHtmlPlain(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $withoutScripts = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
        $stripped       = strip_tags($withoutScripts);
        $decoded        = html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $decoded));
    }

    /**
     * Translittère une chaîne arbitraire en slug ASCII `[a-z0-9-]` borné en longueur.
     * Utilisable par tout provider ayant besoin d'identifiants ou chemins ASCII sûrs.
     */
    public static function slugifyAscii(string $rawText, int $maxLength = 60, string $fallback = 'document'): string
    {
        $plain = self::stripHtmlPlain($rawText);
        $ascii = strtr($plain, self::ACCENT_MAP);

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $ascii);
            if (is_string($converted) && $converted !== '') {
                $ascii = $converted;
            }
        }

        $lower = strtolower($ascii);
        $slug  = (string) preg_replace('/[^a-z0-9]+/', '-', $lower);
        $slug  = trim($slug, '-');
        $slug  = substr($slug, 0, max(1, $maxLength));
        $slug  = rtrim($slug, '-');

        return $slug !== '' ? $slug : $fallback;
    }

    /**
     * Génère le document texte plat mono-ligne avec ponctuation finale garantie pour un chunking/embedding optimal.
     *
     * @return array{title: string, content: string}
     */
    public static function buildFlatDocument(string $rawTitle, string $cleanMarkdown, string $rawExcerpt = ''): array
    {
        $title   = self::stripHtmlPlain($rawTitle);
        $excerpt = self::stripHtmlPlain($rawExcerpt);

        $flatBody = '';
        if (trim($cleanMarkdown) !== '') {
            $text = (string) preg_replace('/^[-*+]\s+(.+)$/m', "$1\n", $cleanMarkdown);
            $text = (string) preg_replace('/^#{1,6}\s+/m', '', $text);
            $text = (string) preg_replace('/^>\s?/m', '', $text);
            $text = (string) preg_replace('/(\*\*|__)(.*?)\1/s', '$2', $text);
            $text = (string) preg_replace('/(?<!\w)(\*|_)(?!\s)(.+?)(?<!\s)\1(?!\w)/s', '$2', $text);
            $text = (string) preg_replace('/\\\\([*_#\-`~>\[\]()!])/', '$1', $text);
            $text = str_replace('`', '', $text);

            $blocks   = preg_split("/\n{2,}/", $text) ?: [];
            $segments = [];

            foreach ($blocks as $block) {
                $normalizedBlock = trim((string) preg_replace('/\s+/u', ' ', $block));
                if ($normalizedBlock === '') {
                    continue;
                }

                if (!preg_match('/[.,!?:;…\-–—][”"»\')\]]*$/u', $normalizedBlock)) {
                    $normalizedBlock .= '.';
                }

                $segments[] = $normalizedBlock;
            }

            $flatBody = implode(' ', $segments);
        }

        if ($flatBody === '' && $excerpt === '') {
            return ['title' => $title, 'content' => ''];
        }

        $lines = [$title, ''];
        if ($excerpt !== '') {
            $lines[] = 'Excerpt: ' . $excerpt;
        }
        if ($flatBody !== '') {
            $lines[] = $flatBody;
        }

        return [
            'title'   => $title,
            'content' => implode("\n", $lines),
        ];
    }

    /**
     * Calcule le payload agnostique d'un document à indexer dans la Vector DB, en utilisant le `$documentLabel`
     * fourni par `ProviderInterface::buildDocumentLabel()`.
     *
     * @param array<string, string|int> $extraMetadata
     * @return array{label: string, content: string, metadata: array<string, string>, hash: string}
     */
    public static function computePayload(
        string $rawTitle,
        string $cleanMarkdown,
        string $canonicalUrl,
        string $language,
        string $documentLabel,
        string $rawExcerpt = '',
        string $siteNamespace = '',
        array $extraMetadata = []
    ): array {
        $built   = self::buildFlatDocument($rawTitle, $cleanMarkdown, $rawExcerpt);
        $title   = $built['title'];
        $content = $built['content'];

        $metadata = [
            'language' => $language,
            'url'      => $canonicalUrl,
            'title'    => $title,
        ];

        foreach ($extraMetadata as $key => $value) {
            if ($value !== '' && $value !== null) {
                $metadata[(string) $key] = (string) $value;
            }
        }

        $encodedMeta = (string) json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash        = md5($siteNamespace . $documentLabel . '|' . $encodedMeta . '|' . $content);

        return [
            'label'    => $documentLabel,
            'content'  => $content,
            'metadata' => $metadata,
            'hash'     => $hash,
        ];
    }
}
