<?php

namespace GeoOptimizer\Service;

use GeoOptimizer\Core\Content\FlatTextFormatter;
use GeoOptimizer\Core\Contract\ProviderInterface;
use GeoOptimizer\Helper;
use GeoOptimizer\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

class VectorIndexer
{
    public const CRON_HOOK = 'geoopt_run_kb_ingestion_cron';

    public function __construct()
    {
        add_action('save_post', [$this, 'on_save_post'], 30, 3);
        add_action('wp_trash_post', [$this, 'on_delete_post']);
        add_action('before_delete_post', [$this, 'on_delete_post']);

        add_action(self::CRON_HOOK, [$this, 'execute_scheduled_ingestion']);

        add_action('wp_ajax_geo_opt_vector_batch', [$this, 'ajax_sync_batch']);
        add_action('wp_ajax_geo_opt_start_ingestion', [$this, 'ajax_start_ingestion']);
        add_action('wp_ajax_geo_opt_ingestion_status', [$this, 'ajax_ingestion_status']);
        add_action('wp_ajax_geo_opt_vector_purge', [$this, 'ajax_purge_kb']);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('geoopt sync', [$this, 'cli_sync']);
            \WP_CLI::add_command('geoopt sync-s3', [$this, 'cli_sync']); // Alias rétrocompatible
            \WP_CLI::add_command('geoopt ingest', [$this, 'cli_start_ingestion']);
        }
    }

    private static function provider(): ProviderInterface
    {
        return Plugin::get_provider();
    }

    public static function get_indexable_post_types(): array
    {
        $selected = array_values(array_filter(array_map('sanitize_key', (array) Plugin::get_option('post_types', []))));
        $viewable = Helper::get_viewable_post_types();
        $types    = array_values(array_intersect($selected, $viewable));

        return (array) apply_filters('geoopt_indexable_post_types', $types);
    }

    public static function is_publicly_indexable(\WP_Post $post): bool
    {
        if ($post->post_type === 'attachment') {
            return false;
        }

        $pt_obj = get_post_type_object($post->post_type);
        if (!$pt_obj || !$pt_obj->public) {
            return false;
        }

        if (function_exists('is_post_type_viewable') && !is_post_type_viewable($pt_obj)) {
            return false;
        }

        if ($post->post_status !== 'publish' || !empty($post->post_password)) {
            return false;
        }

        if ((int) get_post_meta($post->ID, '_yoast_wpseo_meta-robots-noindex', true) === 1) {
            return false;
        }

        return true;
    }

    public static function is_indexable(\WP_Post $post): bool
    {
        if (!in_array($post->post_type, self::get_indexable_post_types(), true)) {
            return false;
        }

        return self::is_publicly_indexable($post);
    }

    /**
     * Génère le document texte plat agnostique pour l'indexation vectorielle.
     *
     * @return array{title: string, content: string}
     */
    public static function build_flat_document(\WP_Post $post): array
    {
        $markdown = ContentExtractor::get_clean_markdown($post, true, false);

        return FlatTextFormatter::buildFlatDocument(
            (string) get_the_title($post),
            $markdown,
            (string) $post->post_excerpt
        );
    }

    /**
     * Délègue au provider actif la création du label/identifiant document selon ses contraintes propres (AWS S3, Azure...).
     */
    public static function build_document_label(string $title): string
    {
        return self::provider()->buildDocumentLabel($title);
    }

    public static function compute_post_payload(\WP_Post $post): array
    {
        $raw_title = (string) get_the_title($post);
        $markdown  = ContentExtractor::get_clean_markdown($post, true, false);
        $url       = Helper::normalize_prod_url((string) get_permalink($post));
        $lang      = Helper::get_post_language($post->ID);
        $label     = self::build_document_label($raw_title);
        $blog_id   = function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
        $site_ns   = (function_exists('is_multisite') && is_multisite()) ? "b{$blog_id}-" : '';

        return FlatTextFormatter::computePayload(
            $raw_title,
            $markdown,
            $url,
            $lang,
            $label,
            (string) $post->post_excerpt,
            $site_ns,
            ['blog_id' => (string) $blog_id]
        );
    }

    public function ajax_purge_kb(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Action réservée aux administrateurs.'], 403);
        }

        $next_token = sanitize_text_field(wp_unslash($_POST['next_token'] ?? ''));
        $raw_scope  = sanitize_key(wp_unslash($_POST['scope'] ?? 'site'));
        $scope      = ($raw_scope === 'all' && (!function_exists('is_multisite') || !is_multisite() || current_user_can('manage_network')))
            ? 'all'
            : 'site';

        try {
            $provider = self::provider();
            $result   = $provider->purgeDocuments($next_token ?: null, $scope);

            if (empty($result['next_token'])) {
                if ($scope === 'all' && function_exists('is_multisite') && is_multisite() && function_exists('get_sites')) {
                    $site_ids = get_sites(['fields' => 'ids', 'number' => 100]);
                    foreach ($site_ids as $blog_id) {
                        switch_to_blog((int) $blog_id);
                        self::clear_all_vector_post_metas();
                        restore_current_blog();
                    }
                } else {
                    self::clear_all_vector_post_metas();
                }

                $sync = $provider->triggerSync();
                if (!empty($sync['started'])) {
                    update_option('geoopt_kb_dirty', 0, false);
                    update_option('geoopt_last_ingestion_job', $sync['job'], false);
                } else {
                    self::schedule_ingestion_job(120);
                }
                $result['sync'] = $sync;
            }

            wp_send_json_success($result);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * Synchronise un post vers le provider Vector DB actif (ou le retire s'il n'est plus indexable).
     */
    public function sync_post(int $post_id, bool $force = false, bool $schedule_job = true): string
    {
        $post = get_post($post_id);
        if (!$post) {
            return 'skipped';
        }

        if (!self::is_indexable($post)) {
            $removed = $this->remove_post($post_id, $schedule_job);
            return $removed ? 'deleted' : 'skipped';
        }

        $payload = self::compute_post_payload($post);
        if ($payload['content'] === '') {
            return 'empty';
        }

        $old_hash   = (string) get_post_meta($post_id, '_geoopt_vector_hash', true);
        $old_synced = (string) get_post_meta($post_id, '_geoopt_vector_synced_at', true);

        if (!$force && $old_hash !== '' && $old_hash === $payload['hash'] && $old_synced !== '') {
            return 'unchanged';
        }

        $remote_key = self::provider()->upsertDocument(
            (string) $post_id,
            $payload['label'],
            $payload['content'],
            $payload['metadata']
        );

        update_post_meta($post_id, '_geoopt_vector_hash', $payload['hash']);
        update_post_meta($post_id, '_geoopt_vector_key', $remote_key);
        update_post_meta($post_id, '_geoopt_vector_synced_at', current_time('mysql'));

        if ($schedule_job) {
            self::schedule_ingestion_job();
        } else {
            update_option('geoopt_kb_dirty', 1, false);
        }

        return 'indexed';
    }

    /**
     * Supprime un post de la Vector DB du provider actif et nettoie ses métadonnées locales.
     */
    public function remove_post(int $post_id, bool $schedule_job = true): bool
    {
        $had_sync = (bool) get_post_meta($post_id, '_geoopt_vector_synced_at', true)
            || (bool) get_post_meta($post_id, '_geoopt_vector_key', true)
            || (bool) get_post_meta($post_id, '_geoopt_s3_key', true);

        $deleted_count = 0;
        if ($had_sync) {
            try {
                $deleted_count = self::provider()->deleteDocument((string) $post_id);
            } catch (\Throwable $e) {
                error_log('[GEOOPT Vector Delete Error] Post #' . $post_id . ': ' . $e->getMessage());
            }
        }

        delete_post_meta($post_id, '_geoopt_vector_hash');
        delete_post_meta($post_id, '_geoopt_vector_key');
        delete_post_meta($post_id, '_geoopt_s3_key');
        delete_post_meta($post_id, '_geoopt_vector_synced_at');

        if ($deleted_count > 0) {
            if ($schedule_job) {
                self::schedule_ingestion_job();
            } else {
                update_option('geoopt_kb_dirty', 1, false);
            }
            return true;
        }

        return false;
    }

    public static function schedule_ingestion_job(int $delay = 300): void
    {
        update_option('geoopt_kb_dirty', 1, false);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + $delay, self::CRON_HOOK);
        }
    }

    public function execute_scheduled_ingestion(): void
    {
        if (!get_option('geoopt_kb_dirty')) {
            return;
        }

        try {
            $res = self::provider()->triggerSync();

            if (!empty($res['started'])) {
                update_option('geoopt_kb_dirty', 0, false);
                update_option('geoopt_last_ingestion_job', $res['job'] ?? null, false);
            } elseif (($res['reason'] ?? '') === 'already_running') {
                wp_schedule_single_event(time() + 180, self::CRON_HOOK);
            } else {
                update_option('geoopt_kb_dirty', 0, false);
            }
        } catch (\Throwable $e) {
            error_log('[GEOOPT Vector Ingestion Error] ' . $e->getMessage());
            wp_schedule_single_event(time() + 300, self::CRON_HOOK);
        }
    }

    public function on_save_post(int $post_id, \WP_Post $post, bool $update): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!Plugin::is_enabled() || !Plugin::is_vector_configured()) return;

        $allowed_types = self::get_indexable_post_types();
        if (!in_array($post->post_type, $allowed_types, true)) return;

        try {
            $this->sync_post($post_id, false, true);
        } catch (\Throwable $e) {
            error_log('[GEOOPT Vector Sync Error] Post #' . $post_id . ': ' . $e->getMessage());
        }
    }

    public function on_delete_post(int $post_id): void
    {
        if (!Plugin::is_enabled() || !Plugin::is_vector_configured()) return;
        $this->remove_post($post_id, true);
    }

    public function ajax_sync_batch(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        $ids     = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));
        $force   = !empty($_POST['force']);
        $is_last = !empty($_POST['is_last']);

        $can_sync = current_user_can('edit_others_posts')
            || (count($ids) === 1 && current_user_can('edit_post', $ids[0]));

        if (!$can_sync) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        $stats = ['indexed' => 0, 'unchanged' => 0, 'deleted' => 0, 'skipped' => 0, 'errors' => []];

        foreach ($ids as $id) {
            try {
                $status = $this->sync_post($id, $force, false);
                if (isset($stats[$status])) {
                    $stats[$status]++;
                } else {
                    $stats['skipped']++;
                }
            } catch (\Throwable $e) {
                $stats['errors'][] = "Post #{$id}: " . $e->getMessage();
            }
        }

        if ($is_last && get_option('geoopt_kb_dirty')) {
            self::schedule_ingestion_job(60);
        }

        wp_send_json_success($stats);
    }

    public function ajax_start_ingestion(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('edit_others_posts')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        try {
            $res = self::provider()->triggerSync();
            if (!empty($res['started'])) {
                update_option('geoopt_kb_dirty', 0, false);
                update_option('geoopt_last_ingestion_job', $res['job'] ?? null, false);
            }
            wp_send_json_success($res);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    public function ajax_ingestion_status(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('edit_others_posts')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        try {
            $provider  = self::provider();
            $job       = $provider->getSyncStatus();
            $with_docs = !empty($_POST['count_docs']);
            $doc_count = $with_docs ? $provider->countIndexedDocuments() : null;

            if ($job) {
                update_option('geoopt_last_ingestion_job', $job, false);
            }

            wp_send_json_success([
                'job'       => $job,
                'kb_dirty'  => (bool) get_option('geoopt_kb_dirty'),
                'next_cron' => wp_next_scheduled(self::CRON_HOOK) ?: null,
                'doc_count' => $doc_count,
            ]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    public function cli_sync($args, $assoc_args): void
    {
        $force = isset($assoc_args['force']);
        $types = self::get_indexable_post_types();

        if (empty($types)) {
            \WP_CLI::warning('Aucun type de publication sélectionné dans les réglages GEO Optimizer.');
            return;
        }

        $ids = get_posts([
            'post_type'      => $types,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        $progress = \WP_CLI\Utils\make_progress_bar('Synchronisation Vector DB', count($ids));
        $changed  = 0;

        foreach ($ids as $id) {
            try {
                $res = $this->sync_post((int) $id, $force, false);
                if ($res === 'indexed') $changed++;
            } catch (\Throwable $e) {
                \WP_CLI::warning("Erreur Post #{$id} : " . $e->getMessage());
            }
            $progress->tick();
        }

        $progress->finish();
        if ($changed > 0) {
            self::schedule_ingestion_job(30);
        }
        \WP_CLI::success("{$changed} pages mises à jour dans la Vector DB.");
    }

    public function cli_start_ingestion(): void
    {
        $res = self::provider()->triggerSync();
        if (!empty($res['started'])) {
            update_option('geoopt_kb_dirty', 0, false);
            \WP_CLI::success('Synchronisation Vector DB démarrée : ' . ($res['job']['id'] ?? ''));
        } else {
            \WP_CLI::warning('Une synchronisation Vector DB est déjà en cours (' . ($res['job']['status'] ?? '') . ').');
        }
    }

    private static function clear_all_vector_post_metas(): void
    {
        delete_post_meta_by_key('_geoopt_vector_hash');
        delete_post_meta_by_key('_geoopt_vector_key');
        delete_post_meta_by_key('_geoopt_s3_key');
        delete_post_meta_by_key('_geoopt_vector_synced_at');
    }
}
