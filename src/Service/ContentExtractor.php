<?php

namespace GeoOptimizer\Service;

use GeoOptimizer\Core\Content\HtmlToMarkdownCleaner;
use GeoOptimizer\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

class ContentExtractor
{
    public const XPATH_EXCLUDED_NODES = HtmlToMarkdownCleaner::XPATH_EXCLUDED_NODES;

    private static bool $rendering_export = false;

    public static function is_rendering_export(): bool
    {
        return self::$rendering_export;
    }

    /**
     * Rend les blocs Gutenberg (ou `the_content`) sous verrou `is_rendering_export()`, hors blocs IA non validés.
     */
    public static function get_rendered_html($post, bool $include_reviewed_ai_blocks = false): string
    {
        $post = get_post($post);
        if (!$post || empty($post->post_content)) {
            return '';
        }

        $summary_block = Plugin::get_option('summary_block_name', '');
        $faq_block     = Plugin::get_option('faq_block_name', '');
        $ai_blocks     = array_filter([$summary_block, $faq_block]);

        $exclude_ai = true;
        if ($include_reviewed_ai_blocks) {
            $eval       = Evaluation::get($post->ID);
            $exclude_ai = !empty($eval['needs_review']);
        }

        $prev_post              = $GLOBALS['post'] ?? null;
        $GLOBALS['post']        = $post;
        self::$rendering_export = true;
        setup_postdata($post);

        $filtered_html = '';

        try {
            if (!function_exists('has_blocks') || has_blocks($post->post_content)) {
                $blocks = parse_blocks($post->post_content);

                foreach ($blocks as $block) {
                    $name = $block['blockName'] ?? '';
                    if ($exclude_ai && $name && in_array($name, $ai_blocks, true)) {
                        continue;
                    }
                    $filtered_html .= render_block($block);
                }
            } else {
                $post_content  = function_exists('get_the_content') ? get_the_content() : $post->post_content;
                $filtered_html = (string) apply_filters('the_content', $post_content);
            }
        } finally {
            self::$rendering_export = false;
            if ($prev_post instanceof \WP_Post) {
                $GLOBALS['post'] = $prev_post;
                setup_postdata($prev_post);
            } else {
                wp_reset_postdata();
            }
        }

        return trim($filtered_html);
    }

    public static function get_clean_markdown($post, bool $include_reviewed_ai_blocks = false, bool $keep_links = false): string
    {
        $post = get_post($post);
        if (!($post instanceof \WP_Post)) {
            return '';
        }

        $html     = self::get_rendered_html($post, $include_reviewed_ai_blocks);
        $markdown = self::to_markdown($html, $keep_links);

        return trim((string) apply_filters('geoopt_clean_markdown', $markdown, $post, $include_reviewed_ai_blocks, $keep_links));
    }

    public static function to_markdown(string $html, bool $keep_links = false): string
    {
        return HtmlToMarkdownCleaner::clean($html, $keep_links, home_url(), is_ssl());
    }
}
