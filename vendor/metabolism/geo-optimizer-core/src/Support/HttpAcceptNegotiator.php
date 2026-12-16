<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Support;

final class HttpAcceptNegotiator
{
    public static function prefersMarkdown(string $acceptHeader): bool
    {
        $lower = strtolower(trim($acceptHeader));
        if ($lower === '' || (!str_contains($lower, 'text/markdown') && !str_contains($lower, 'text/x-markdown'))) {
            return false;
        }

        $markdownQuality = 0.0;
        $htmlQuality     = 0.0;

        foreach (explode(',', $lower) as $part) {
            $segments = array_map('trim', explode(';', trim($part)));
            $mime     = $segments[0] ?? '';
            $quality  = 1.0;

            foreach (array_slice($segments, 1) as $param) {
                if (str_starts_with($param, 'q=')) {
                    $quality = max(0.0, min(1.0, (float) substr($param, 2)));
                }
            }

            if ($mime === 'text/markdown' || $mime === 'text/x-markdown') {
                $markdownQuality = max($markdownQuality, $quality);
            } elseif ($mime === 'text/html' || $mime === 'application/xhtml+xml') {
                $htmlQuality = max($htmlQuality, $quality);
            }
        }

        return $markdownQuality > 0.0 && $markdownQuality >= $htmlQuality;
    }
}
