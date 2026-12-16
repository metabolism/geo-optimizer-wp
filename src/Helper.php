<?php

namespace GeoOptimizer;

use GeoOptimizer\Core\Rag\PromptLoader;
use GeoOptimizer\Core\Support\Crypto;
use GeoOptimizer\Core\Support\UrlNormalizer;

if (!defined('ABSPATH')) {
    exit;
}

class Helper
{
    public static function get_viewable_post_types(): array
    {
        $types = get_post_types(['public' => true], 'names');
        unset($types['attachment']);

        if (function_exists('is_post_type_viewable')) {
            $types = array_filter($types, 'is_post_type_viewable');
        }

        return array_values($types);
    }

    public static function encrypt_secret($plaintext): string
    {
        return Crypto::encrypt((string) $plaintext, LOGGED_IN_KEY . LOGGED_IN_SALT);
    }

    public static function decrypt_secret($cipher_data): string
    {
        return Crypto::decrypt((string) $cipher_data, LOGGED_IN_KEY . LOGGED_IN_SALT);
    }

    public static function get_prompt(string $name, array $data): string
    {
        $overrideDir = is_dir(GEOOPT_DIR . '/prompt') ? GEOOPT_DIR . '/prompt' : null;
        return (new PromptLoader($overrideDir))->render($name, $data);
    }

    public static function get_post_language(int $post_id = 0): string
    {
        $lang = '';

        if ($post_id > 0 && has_filter('wpml_post_language_details')) {
            $details = apply_filters('wpml_post_language_details', null, $post_id);
            if (is_array($details) && !empty($details['language_code'])) {
                $lang = $details['language_code'];
            }
        }

        if ($lang === '' && $post_id > 0 && function_exists('pll_get_post_language')) {
            $pll = pll_get_post_language($post_id, 'slug');
            if (!empty($pll)) {
                $lang = $pll;
            }
        }

        if ($lang === '') {
            $locale = get_locale();
            $lang   = explode('_', str_replace('-', '_', $locale))[0] ?? 'fr';
        }

        return strtolower(substr(trim($lang), 0, 2)) ?: 'fr';
    }

    public static function normalize_prod_url(string $url): string
    {
        $prod_host = trim((string) Plugin::get_option('prod_host', ''));
        return UrlNormalizer::normalizeProdUrl($url, home_url(), $prod_host);
    }
}
