<?php

namespace GeoOptimizer;

use GeoOptimizer\Core\Content\SchemaBuilder;
use GeoOptimizer\Core\Rag\PromptLoader;
use GeoOptimizer\Core\Rag\RagGenerator;
use GeoOptimizer\Core\Support\EvaluationCalculator;
use GeoOptimizer\Service\ContentExtractor;
use GeoOptimizer\Service\Evaluation;
use GeoOptimizer\Service\VectorIndexer;

if (!defined('ABSPATH')) {
    exit;
}

class Generation
{
    public const TIMING_OPTION = 'geoopt_generation_timing';
    public const DEFAULT_DURATION_SECONDS = EvaluationCalculator::DEFAULT_DURATION_SECONDS;

    public function __construct()
    {
        add_action('wp_ajax_geo_opt_check_connection', [$this, 'check_connection_handler']);
        add_action('geo_opt_generate', [$this, 'generate_content'], 10, 2);
        add_action('wp_ajax_geo_opt_generate', [$this, 'ajax_generate_handler']);
    }

    public function ajax_generate_handler(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        $post_id = intval($_POST['post_id'] ?? 0);
        $post    = get_post($post_id);

        if (!$post) {
            wp_send_json_error(['message' => 'Post introuvable.'], 404);
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'Autorisation refusée.'], 403);
        }

        $custom_instruction = sanitize_textarea_field(wp_unslash($_POST['custom_instruction'] ?? ''));
        $update_seo_meta    = filter_var($_POST['update_seo_meta'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $rewrite_blocs      = filter_var($_POST['rewrite_blocs'] ?? false, FILTER_VALIDATE_BOOLEAN);

        try {
            $geo_evaluation = $this->generate_content($post, [
                'custom_instruction' => $custom_instruction,
                'update_seo_meta'    => $update_seo_meta,
                'rewrite_blocs'      => $rewrite_blocs,
            ]);

            wp_send_json_success(['evaluation' => $geo_evaluation]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    public function generate_content($post, $attrs = []): array
    {
        $post = get_post($post);
        if (!($post instanceof \WP_Post)) {
            throw new \Exception('Article/Page introuvable.');
        }

        $config          = Plugin::get_core_config();
        $provider        = Plugin::get_provider();
        $permalink       = (string) get_permalink($post);
        $target_markdown = ContentExtractor::get_clean_markdown($post, false, false);
        $override_dir    = is_dir(GEOOPT_DIR . '/prompt') ? GEOOPT_DIR . '/prompt' : null;
        $rag_generator   = new RagGenerator($provider, new PromptLoader($override_dir));

        $cur_site_ns = $config->siteNamespace;

        $result = $rag_generator->generate(
            [
                'entity_key'         => (string) $post->ID,
                'title'              => (string) get_the_title($post),
                'url'                => $permalink,
                'filter_url'         => Helper::normalize_prod_url($permalink),
                'language'           => Helper::get_post_language($post->ID),
                'brand'              => (string) get_bloginfo('name'),
                'markdown'           => $target_markdown,
                'custom_instruction' => (string) ($attrs['custom_instruction'] ?? ''),
            ],
            $config,
            static function (array $passage) use ($cur_site_ns): ?array {
                $passage_ns = (string) ($passage['site_namespace'] ?? '');
                if ($passage_ns !== '' && $cur_site_ns !== '' && $passage_ns !== $cur_site_ns) {
                    return null;
                }

                $related_id = (int) ($passage['entity_key'] ?? ($passage['post_id'] ?? 0));
                if ($related_id <= 0 && !empty($passage['url']) && function_exists('url_to_postid')) {
                    $related_id = (int) url_to_postid((string) $passage['url']);
                }

                $related_post = $related_id > 0 ? get_post($related_id) : null;
                if (!($related_post instanceof \WP_Post) || !VectorIndexer::is_indexable($related_post)) {
                    return null;
                }

                return [
                    'entity_key' => (string) $related_post->ID,
                    'title'      => (string) get_the_title($related_post),
                    'url'        => (string) get_permalink($related_post),
                    'markdown'   => ContentExtractor::get_clean_markdown($related_post, false, false),
                ];
            }
        );

        $response = $result['response'];

        if (!empty(Plugin::get_option('debug_mode'))) {
            update_post_meta($post->ID, '_geoopt_debug_prompts', array_merge(
                ['captured_at' => current_time('mysql')],
                $result['debug']
            ));
        }

        if (!empty($attrs['update_seo_meta'])) {
            self::update_seo($post, $response);
        }

        $prev_eval       = Evaluation::get($post->ID);
        $blocks_modified = self::insert_blocks($post, $response, !empty($attrs['rewrite_blocs']), $prev_eval);
        Evaluation::update_hash($post);

        $seo_title    = get_post_meta($post->ID, '_yoast_wpseo_title', true);
        $seo_metadesc = get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);

        $eval = [
            'has_summary'      => $blocks_modified['summary'] || !empty($prev_eval['has_summary']),
            'has_faq'          => $blocks_modified['faq'] || !empty($prev_eval['has_faq']),
            'last_generated'   => current_time('mysql'),
            'validated_at'     => $blocks_modified['any'] ? '' : (string) ($prev_eval['validated_at'] ?? ''),
            'model'            => Plugin::get_option('model'),
            'provider'         => Plugin::get_option('provider'),
            'needs_review'     => $blocks_modified['any'] ? true : !empty($prev_eval['needs_review']),
            'is_outdated'      => false,
            'choices'          => sanitize_text_field((string) ($response['choices'] ?? '')),
            'has_discrepancy'  => !empty($response['discrepancies'] ?? ''),
            'discrepancy_txt'  => (string) ($response['discrepancies'] ?? ''),
            'has_seo_title'    => !empty($seo_title),
            'has_seo_metadesc' => !empty($seo_metadesc),
        ];

        self::record_duration($result['duration_seconds']);

        return Evaluation::set($post->ID, $eval);
    }

    public static function get_avg_duration(): float
    {
        $durations = get_option(self::TIMING_OPTION, []);
        return EvaluationCalculator::computeAverageDuration(is_array($durations) ? $durations : []);
    }

    public static function record_duration(float $seconds): void
    {
        $durations = get_option(self::TIMING_OPTION, []);
        $updated   = EvaluationCalculator::appendDuration(is_array($durations) ? $durations : [], $seconds);
        update_option(self::TIMING_OPTION, $updated, false);
    }

    public function check_connection_handler(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        try {
            $provider = Plugin::get_provider();
            $provider->checkConnection();

            update_option('geoopt_enabled', true);
            wp_send_json_success([
                'message'  => 'Connexion et modèle validés avec succès.',
                'provider' => $provider->getName(),
            ]);
        } catch (\Throwable $t) {
            update_option('geoopt_enabled', false);
            wp_send_json_error(['message' => $t->getMessage()]);
        }
    }

    private static function update_seo(\WP_Post $post, array $data): void
    {
        if (isset($data['seo_title'])) {
            update_post_meta($post->ID, '_yoast_wpseo_title', sanitize_text_field($data['seo_title']));
        }
        if (isset($data['seo_description'])) {
            update_post_meta($post->ID, '_yoast_wpseo_metadesc', sanitize_textarea_field($data['seo_description']));
        }
    }

    /**
     * @return array{summary: bool, faq: bool, any: bool}
     */
    private static function insert_blocks(\WP_Post $post, array $data, bool $overwrite = false, ?array $eval = null): array
    {
        $options = Plugin::get_option();
        $eval    = $eval ?? Evaluation::get($post->ID);

        $summary_block = (string) ($options['summary_block_name'] ?? '');
        $faq_block     = (string) ($options['faq_block_name'] ?? '');
        $summary_pos   = isset($options['summary_block_position']) ? (int) $options['summary_block_position'] : 1;
        $faq_pos       = isset($options['faq_block_position']) ? (int) $options['faq_block_position'] : -1;

        $insert_summary = ($overwrite || empty($eval['has_summary'])) && !empty($data['summary']) && $summary_block !== '';
        $insert_faq     = ($overwrite || empty($eval['has_faq'])) && !empty($data['faq']) && $faq_block !== '';

        if (!$insert_summary && !$insert_faq) {
            return ['summary' => false, 'faq' => false, 'any' => false];
        }

        Evaluation::set($post->ID, [
            'needs_review' => true,
            'validated_at' => '',
        ]);

        if ($insert_summary) {
            $summary = [
                ($options['acf_summary_field'] ?? '') => SchemaBuilder::buildHtmlList($data['summary']),
            ];
            self::insert_block($post, $summary_block, $summary, $summary_pos);
        }

        if ($insert_faq) {
            $repeater_name = (string) ($options['acf_faq_repeater_field'] ?? '');
            $q_field_name  = (string) ($options['acf_faq_q_field'] ?? '');
            $a_field_name  = (string) ($options['acf_faq_a_field'] ?? '');

            $faq = [
                $repeater_name => count($data['faq']),
            ];

            foreach ($data['faq'] as $index => $item) {
                $q_val = sanitize_text_field($item['question'] ?? '');
                $a_val = wp_kses_post(trim($item['answer'] ?? ''));

                $faq["{$repeater_name}_{$index}_{$q_field_name}"] = $q_val;
                $faq["{$repeater_name}_{$index}_{$a_field_name}"] = $a_val;
            }

            self::insert_block($post, $faq_block, $faq, $faq_pos);
        }

        return [
            'summary' => $insert_summary,
            'faq'     => $insert_faq,
            'any'     => true,
        ];
    }

    private static function insert_block(\WP_Post &$post, string $block_name, array $block_data, int $position = 1): void
    {
        if ($block_name === '') {
            return;
        }

        foreach ($block_data as $name => $value) {
            if (str_starts_with((string) $name, '_')) {
                continue;
            }
            $key = self::get_acf_block_field_key($block_name, (string) $name);
            if ($key) {
                $block_data['_' . $name] = $key;
            }
        }

        $new_block = [
            'blockName'    => $block_name,
            'attrs'        => [
                'name'      => $block_name,
                'data'      => $block_data,
                'className' => 'is-pending-review',
                'mode'      => 'preview',
            ],
            'innerBlocks'  => [],
            'innerHTML'    => '',
            'innerContent' => [],
        ];

        global $wpdb;
        $fresh_content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post->ID));
        if ($fresh_content === '') {
            $fresh_content = $post->post_content;
        }

        $existing_blocks = parse_blocks($fresh_content);

        $filtered_blocks = array_values(array_filter($existing_blocks, static function ($block) use ($block_name) {
            if (empty($block['blockName']) && trim($block['innerHTML'] ?? '') === '') {
                return false;
            }
            return ($block['blockName'] ?? '') !== $block_name;
        }));

        $count        = count($filtered_blocks);
        $target_index = $position < 0
            ? max(0, $count + $position + 1)
            : min($position, $count);

        array_splice($filtered_blocks, $target_index, 0, [$new_block]);

        $updated_content = serialize_blocks($filtered_blocks);

        wp_update_post([
            'ID'           => $post->ID,
            'post_content' => wp_slash($updated_content),
        ]);

        clean_post_cache($post->ID);
        $post->post_content = $updated_content;
    }

    private static function get_acf_block_field_key(string $block_name, string $field_name, ?string $subfield_name = null): ?string
    {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return null;
        }

        $groups = acf_get_field_groups(['block' => $block_name]);
        if (empty($groups)) {
            return null;
        }

        foreach ($groups as $group) {
            $fields = acf_get_fields($group['key']);
            if (empty($fields)) {
                continue;
            }

            foreach ($fields as $field) {
                if ($field['name'] === $field_name) {
                    if (!empty($subfield_name) && !empty($field['sub_fields'])) {
                        foreach ($field['sub_fields'] as $sub_field) {
                            if ($sub_field['name'] === $subfield_name) {
                                return $sub_field['key'];
                            }
                        }
                    }
                    return $field['key'];
                }
            }
        }

        return null;
    }
}
