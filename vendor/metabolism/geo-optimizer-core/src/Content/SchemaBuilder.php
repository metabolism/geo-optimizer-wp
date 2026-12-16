<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Content;

final class SchemaBuilder
{
    /**
     * @param array<int, string>|string $items
     */
    public static function buildHtmlList(array|string $items): string
    {
        $lines = is_array($items) ? $items : explode("\n", $items);
        $html  = '<ul>';

        foreach ($lines as $item) {
            $cleanItem = (string) preg_replace('/^[-*•]\s*/u', '', trim((string) $item));
            if ($cleanItem !== '') {
                $html .= '<li>' . $cleanItem . '</li>';
            }
        }

        $html .= '</ul>';

        return $html;
    }

    /**
     * @param array<int, array{question: string, answer: string}> $faqItems
     * @return array<string, mixed>|null
     */
    public static function buildFaqNode(
        string $canonicalUrl,
        array $faqItems,
        string $providerName = '',
        string $modelId = ''
    ): ?array {
        $questions = [];

        foreach ($faqItems as $item) {
            $question = FlatTextFormatter::stripHtmlPlain((string) ($item['question'] ?? ''));
            $answer   = trim((string) ($item['answer'] ?? ''));

            if ($question !== '' && $answer !== '') {
                $questions[] = [
                    '@type'          => 'Question',
                    'name'           => $question,
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text'  => $answer,
                    ],
                ];
            }
        }

        if (empty($questions)) {
            return null;
        }

        $faqNode = [
            '@type'              => 'FAQPage',
            '@id'                => $canonicalUrl . '#geo-faq',
            'isPartOf'           => ['@id' => $canonicalUrl],
            'mainEntity'         => $questions,
            'additionalProperty' => [
                [
                    '@type' => 'PropertyValue',
                    'name'  => 'ai-disclosure',
                    'value' => 'ai-assisted',
                ],
            ],
        ];

        if ($providerName !== '' || $modelId !== '') {
            $contributor = [
                '@type' => 'SoftwareApplication',
                'name'  => $providerName !== '' ? $providerName : 'AI Editorial Assistant',
            ];
            if ($modelId !== '') {
                $contributor['softwareVersion'] = $modelId;
            }
            $faqNode['contributor'] = $contributor;
        }

        return $faqNode;
    }

    /**
     * @param array<string, mixed> $schemaData
     * @param array<string, mixed> $evaluation
     * @return array<string, mixed>
     */
    public static function enrichWebPageSchema(array $schemaData, string $disclosureLevel, array $evaluation): array
    {
        $hasReviewedAiBlocks = (!empty($evaluation['has_summary']) || !empty($evaluation['has_faq']))
            && empty($evaluation['needs_review']);

        if ($disclosureLevel === '' && !$hasReviewedAiBlocks) {
            return $schemaData;
        }

        $hasExplicitAiLevel = in_array($disclosureLevel, ['ai-assisted', 'ai-autonomous'], true);

        if ($disclosureLevel !== 'human-only' && ($hasExplicitAiLevel || $hasReviewedAiBlocks)) {
            $providerName = (string) ($evaluation['provider'] ?? '');
            $modelId      = (string) ($evaluation['model'] ?? '');

            $aiSoftware = [
                '@type'               => 'SoftwareApplication',
                'name'                => $providerName !== '' ? $providerName : 'AI Editorial Assistant',
                'applicationCategory' => 'Generative AI / Editorial Synthesis',
            ];
            if ($modelId !== '') {
                $aiSoftware['softwareVersion'] = $modelId;
            }

            $roleKey = ($disclosureLevel === 'ai-autonomous') ? 'author' : 'contributor';

            if (isset($schemaData[$roleKey])) {
                $schemaData[$roleKey] = (is_array($schemaData[$roleKey]) && isset($schemaData[$roleKey][0]))
                    ? array_merge($schemaData[$roleKey], [$aiSoftware])
                    : [$schemaData[$roleKey], $aiSoftware];
            } else {
                $schemaData[$roleKey] = $aiSoftware;
            }
        }

        $effectiveDisclosure = in_array($disclosureLevel, ['human-only', 'ai-assisted', 'ai-autonomous'], true)
            ? $disclosureLevel
            : 'ai-assisted';

        $schemaData['creativeWorkStatus'] = !empty($evaluation['needs_review'])
            ? 'Draft / Pending Review'
            : 'Human Supervised and Verified';

        $disclosureProps = [
            [
                '@type' => 'PropertyValue',
                'name'  => 'ai-disclosure',
                'value' => $effectiveDisclosure,
            ],
        ];

        $schemaData['additionalProperty'] = (isset($schemaData['additionalProperty']) && is_array($schemaData['additionalProperty']))
            ? array_merge($schemaData['additionalProperty'], $disclosureProps)
            : $disclosureProps;

        return $schemaData;
    }
}
