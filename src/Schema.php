<?php

namespace GeoOptimizer;

use GeoOptimizer\Core\Content\SchemaBuilder;
use GeoOptimizer\Service\ContentExtractor;
use GeoOptimizer\Service\Evaluation;

if (!defined('ABSPATH')) {
    exit;
}

class Schema
{
    public function __construct()
    {
        add_filter('wpseo_schema_webpage', [$this, 'enrich_yoast_webpage_schema'], 10, 2);
        add_filter('wpseo_schema_article', [$this, 'enrich_yoast_webpage_schema'], 10, 2);
        add_filter('wpseo_schema_graph', [$this, 'append_faq_to_yoast_graph'], 20, 2);
        add_filter('render_block_data', [$this, 'process_block_data'], 10);
        add_action('wp_head', [$this, 'add_header_meta'], 5);
    }

    public function append_faq_to_yoast_graph($graph, $context)
    {
        $post_id = $context->post->ID ?? get_the_ID();
        if (!$post_id) {
            return $graph;
        }

        $evaluation = Evaluation::get($post_id);
        if (!empty($evaluation['needs_review'])) {
            return $graph;
        }

        $post = get_post($post_id);
        if (!$post || empty($post->post_content)) {
            return $graph;
        }

        $faq_block = Plugin::get_option('faq_block_name', 'acf/geo-faq');
        $blocks    = parse_blocks($post->post_content);
        $faq_items = [];

        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === $faq_block && !empty($block['attrs']['data'])) {
                $data           = $block['attrs']['data'];
                $repeater_field = Plugin::get_option('acf_faq_repeater_field', 'items');
                $title_field    = Plugin::get_option('acf_faq_q_field', 'title');
                $answer_field   = Plugin::get_option('acf_faq_a_field', 'description');
                $count          = (int) ($data[$repeater_field] ?? 0);

                for ($i = 0; $i < $count; $i++) {
                    $faq_items[] = [
                        'question' => (string) ($data["{$repeater_field}_{$i}_{$title_field}"] ?? ''),
                        'answer'   => wp_kses_post((string) ($data["{$repeater_field}_{$i}_{$answer_field}"] ?? '')),
                    ];
                }
            }
        }

        $faq_node = SchemaBuilder::buildFaqNode(
            (string) get_permalink($post_id),
            $faq_items,
            (string) ($evaluation['provider'] ?? ''),
            (string) ($evaluation['model'] ?? '')
        );

        if ($faq_node !== null) {
            $graph[] = $faq_node;
        }

        return $graph;
    }

    public function add_header_meta(): void
    {
        if (!is_singular()) {
            return;
        }

        $level = Plugin::get_disclosure_level(get_the_ID());

        if (in_array($level, ['human-only', 'ai-assisted', 'ai-autonomous'], true)) {
            echo '<meta name="ai-disclosure" content="' . esc_attr($level) . '">' . "\n";
        }
    }

    public function process_block_data($parsed_block)
    {
        if (is_admin() || ContentExtractor::is_rendering_export() || empty($parsed_block['blockName'])) {
            return $parsed_block;
        }

        $post_id = get_the_ID();
        if (!$post_id) {
            return $parsed_block;
        }

        $evaluation    = Evaluation::get($post_id);
        $summary_block = Plugin::get_option('summary_block_name', 'acf/geo-resume');
        $faq_block     = Plugin::get_option('faq_block_name', 'acf/geo-faq');
        $attributes    = '';

        if (in_array($parsed_block['blockName'], [$summary_block, $faq_block], true)) {
            $attributes = ' ai-disclosure="ai-assisted"';
            if (!empty($evaluation['provider'])) {
                $attributes .= sprintf(' ai-provider="%s"', esc_attr($evaluation['provider']));
            }
            if (!empty($evaluation['model'])) {
                $attributes .= sprintf(' ai-model="%s"', esc_attr($evaluation['model']));
            }
        }

        $existing_attrs = $parsed_block['attrs']['props'] ?? '';
        if (!is_string($existing_attrs)) {
            return $parsed_block;
        }

        $parsed_block['attrs']['props'] = $existing_attrs . $attributes;

        return $parsed_block;
    }

    public function enrich_yoast_webpage_schema($data, $context)
    {
        $post_id = $context->post->ID ?? get_the_ID();
        if (!$post_id || !is_array($data)) {
            return $data;
        }

        return SchemaBuilder::enrichWebPageSchema(
            $data,
            Plugin::get_disclosure_level($post_id),
            Evaluation::get($post_id)
        );
    }
}
