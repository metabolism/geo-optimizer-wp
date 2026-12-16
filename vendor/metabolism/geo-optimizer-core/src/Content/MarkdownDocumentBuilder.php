<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Content;

final class MarkdownDocumentBuilder
{
    public static function resolveMarkdownUrl(string $permalink, bool $isFrontPage = false): string
    {
        $permalink = trim($permalink);
        if ($permalink === '') {
            return '';
        }

        if (str_contains($permalink, '?')) {
            return $permalink . '&format=markdown';
        }

        $untrailed = rtrim($permalink, '/\\');

        if ($isFrontPage) {
            return $untrailed . '/index.md';
        }

        if (str_ends_with($untrailed, '.html')) {
            return substr($untrailed, 0, -5) . '.md';
        }

        return $untrailed . '.md';
    }

    /**
     * @return array<string, string>
     */
    public static function buildFrontmatterMeta(
        string $title,
        string $canonicalUrl,
        string $publisher,
        string $language,
        string $publishedAt,
        string $updatedAt,
        string $summary = '',
        string $validatedAt = '',
        bool $needsReview = false,
        string $aiDisclosure = ''
    ): array {
        $meta = [
            'title'         => FlatTextFormatter::stripHtmlPlain($title),
            'canonical_url' => trim($canonicalUrl),
            'publisher'     => FlatTextFormatter::stripHtmlPlain($publisher),
            'language'      => trim($language),
            'published_at'  => trim($publishedAt),
            'updated_at'    => trim($updatedAt),
        ];

        if (!$needsReview && trim($validatedAt) !== '') {
            $meta['last_verified'] = trim($validatedAt);
        }

        $cleanSummary = FlatTextFormatter::stripHtmlPlain($summary);
        if ($cleanSummary !== '') {
            $meta['summary'] = $cleanSummary;
        }

        $cleanDisclosure = trim($aiDisclosure);
        if ($cleanDisclosure !== '' && $cleanDisclosure !== 'none') {
            $meta['ai_disclosure'] = $cleanDisclosure;
        }

        return $meta;
    }

    /**
     * @param array<string, mixed> $frontmatterMeta
     */
    public static function assemble(string $title, string $bodyMarkdown, array $frontmatterMeta): string
    {
        $frontmatterLines = ['---'];

        foreach ($frontmatterMeta as $key => $value) {
            if ($value === null || $value === '' || !is_scalar($value)) {
                continue;
            }

            $cleanKey           = (string) preg_replace('/[^a-z0-9_]/i', '_', (string) $key);
            $frontmatterLines[] = sprintf('%s: "%s"', $cleanKey, addcslashes((string) $value, '"\\'));
        }

        $frontmatterLines[] = '---';

        $cleanTitle    = FlatTextFormatter::stripHtmlPlain($title);
        $trimmedBody   = trim($bodyMarkdown);
        $headingPrefix = (!str_starts_with(ltrim($trimmedBody), '# ') && $cleanTitle !== '')
            ? '# ' . $cleanTitle . "\n\n"
            : '';

        return implode("\n", $frontmatterLines) . "\n\n" . $headingPrefix . $trimmedBody . "\n";
    }
}
