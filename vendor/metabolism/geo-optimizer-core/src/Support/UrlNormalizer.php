<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Support;

final class UrlNormalizer
{
    public static function normalizeProdUrl(string $url, string $currentHomeUrl, string $prodHost): string
    {
        $prodHost = trim($prodHost);
        if ($prodHost === '' || $url === '') {
            return $url;
        }

        $strippedProd = (string) preg_replace('#^https?://#i', '', rtrim($prodHost, '/'));
        $prodDomain   = explode('/', $strippedProd)[0];
        $currentHost  = (string) (parse_url($currentHomeUrl, PHP_URL_HOST) ?? '');

        if ($currentHost === '' || $prodDomain === '' || $currentHost === $prodDomain) {
            return $url;
        }

        return (string) preg_replace(
            '#^(https?://)' . preg_quote($currentHost, '#') . '(?=[:/]|$)#i',
            '$1' . $prodDomain,
            $url,
            1
        );
    }

    public static function toAbsoluteUrl(string $href, string $baseUrl, bool $isSsl = true): string
    {
        $href = trim($href);
        if ($href === '') {
            return '';
        }

        if (str_starts_with($href, '//')) {
            return ($isSsl ? 'https:' : 'http:') . $href;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return $href;
        }

        $baseTrimmed = rtrim($baseUrl, '/');
        if ($baseTrimmed === '') {
            return $href;
        }

        if (str_starts_with($href, '/')) {
            return $baseTrimmed . $href;
        }

        return $baseTrimmed . '/' . ltrim($href, './');
    }
}
