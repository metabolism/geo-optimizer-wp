<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Content;

final class LlmsTxtBuilder
{
    /**
     * @param array<string, array<int, array{title: string, url: string, description?: string}>> $sections
     */
    public static function build(string $siteName, string $tagline, string $baseUrl, array $sections): string
    {
        $cleanSiteName = FlatTextFormatter::stripHtmlPlain($siteName);
        $cleanTagline  = FlatTextFormatter::stripHtmlPlain($tagline);
        $cleanBaseUrl  = trim($baseUrl);

        $lines   = [];
        $lines[] = "# {$cleanSiteName}";
        $lines[] = '';

        if ($cleanTagline !== '') {
            $lines[] = "> {$cleanTagline}";
            $lines[] = '';
        }

        $lines[] = "Base URL: {$cleanBaseUrl}";
        $lines[] = '';

        foreach ($sections as $sectionLabel => $items) {
            if (empty($items)) {
                continue;
            }

            $lines[] = '## ' . FlatTextFormatter::stripHtmlPlain((string) $sectionLabel);
            $lines[] = '';

            foreach ($items as $item) {
                $title = FlatTextFormatter::stripHtmlPlain((string) ($item['title'] ?? ''));
                $url   = trim((string) ($item['url'] ?? ''));
                $desc  = FlatTextFormatter::stripHtmlPlain((string) ($item['description'] ?? ''));

                if ($title === '' || $url === '') {
                    continue;
                }

                if ($desc !== '') {
                    $lines[] = sprintf('- [%s](%s): %s', $title, $url, $desc);
                } else {
                    $lines[] = sprintf('- [%s](%s)', $title, $url);
                }
            }

            $lines[] = '';
        }

        return implode("\n", $lines) . "\n";
    }
}
