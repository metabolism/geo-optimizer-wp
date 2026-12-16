<?php

namespace GeoOptimizer;

use GeoOptimizer\Core\Config\GeoConfig;
use GeoOptimizer\Core\Contract\ProviderInterface;
use GeoOptimizer\Core\Provider\ProviderFactory;
use GeoOptimizer\Service\TokenTracker;
use GeoOptimizer\Service\VectorIndexer;

if (!defined('ABSPATH')) {
    exit;
}

class Plugin
{
    public string $version = GEOOPT_VERSION;
    private string $plugin_dir_path;
    private string $plugin_dir_url;

    private static ?self $instance = null;
    private static $options;
    private static $is_enabled;
    private static ?ProviderInterface $provider = null;

    /** @var array<class-string, object> */
    private array $services = [];
    private bool $booted = false;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        self::$options    = get_option('geoopt_settings');
        self::$is_enabled = get_option('geoopt_enabled');

        $this->plugin_dir_path = plugin_dir_path(GEOOPT_FILE);
        $this->plugin_dir_url  = plugin_dir_url(GEOOPT_FILE);
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);
        add_filter('script_loader_tag', [$this, 'add_module_type_attribute'], 10, 3);
        add_action('wp_enqueue_scripts', [$this, 'front_editor_enqueue_styles']);
        add_action('admin_bar_menu', [$this, 'admin_bar_menu'], 90);

        $service_classes = [
            VectorIndexer::class,
            Generation::class,
            Review::class,
            Schema::class,
            LlmsTxt::class,
            Media::class,
        ];

        if (!is_admin()) {
            $service_classes[] = MarkdownNegotiation::class;
        }

        if (is_admin()) {
            $service_classes[] = Settings::class;
            $service_classes[] = Tools::class;
            $service_classes[] = Post::class;
            $service_classes[] = Metabox::class;
            $service_classes[] = Listing::class;
        }

        foreach ($service_classes as $class) {
            $this->services[$class] = new $class();
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function service(string $class): object
    {
        if (!isset($this->services[$class])) {
            $this->services[$class] = new $class();
        }
        return $this->services[$class];
    }

    /**
     * Construit le DTO agnostique `GeoConfig` du Core à partir des réglages WordPress.
     * Les options propres au connecteur cloud actif sont isolées dans `providerSettings`.
     */
    public static function get_core_config(): GeoConfig
    {
        $is_ms         = function_exists('is_multisite') && is_multisite();
        $blog_id       = function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
        $site_ns       = $is_ms ? "b{$blog_id}-" : '';
        $provider_name = (string) self::get_option('provider', 'AWS Bedrock');
        $provider_id   = (string) self::get_option('provider_id', 'aws');

        $provider_settings = (array) apply_filters('geoopt_provider_settings', [
            'aws_region'            => (string) self::get_option('aws_region', 'eu-west-1'),
            'aws_access_key_id'     => Helper::decrypt_secret((string) self::get_option('aws_access_key_id', '')),
            'aws_secret_access_key' => Helper::decrypt_secret((string) self::get_option('aws_secret_access_key', '')),
            'kb_id'                 => trim((string) self::get_option('kb_id', '')),
            'ds_id'                 => trim((string) self::get_option('ds_id', '')),
            's3_bucket'             => trim((string) self::get_option('s3_bucket', '')),
            's3_prefix'             => (string) self::get_option('s3_prefix', 'pages/'),
        ], self::$options);

        return new GeoConfig(
            providerId: $provider_id,
            providerName: $provider_name,
            model: (string) self::get_option('model', 'eu.anthropic.claude-sonnet-4-6'),
            style: (string) self::get_option('style', 'ton clair, professionnel et synthétique'),
            globalGuidelines: (string) self::get_option('global_guidelines', ''),
            faqCount: max(1, (int) self::get_option('faq_count', 4)),
            siteNamespace: $site_ns,
            isRootLegacySite: $is_ms && $blog_id === 1,
            prodHost: trim((string) self::get_option('prod_host', '')),
            providerSettings: $provider_settings,
        );
    }

    /**
     * Factory centralisée du provider actif via `ProviderFactory` (surchargeable via `geoopt_provider_instance`).
     */
    public static function get_provider(): ProviderInterface
    {
        if (self::$provider === null) {
            $filtered = apply_filters('geoopt_provider_instance', null, self::$options);
            if ($filtered instanceof ProviderInterface) {
                self::$provider = $filtered;
            } else {
                self::$provider = ProviderFactory::create(
                    self::get_core_config(),
                    static function (int $in, int $out, int $total, string $modelId): void {
                        TokenTracker::record($in, $out, $total, $modelId);
                    }
                );
            }
        }
        return self::$provider;
    }

    /**
     * Indique si le stockage Vector DB du provider actif est configuré.
     */
    public static function is_vector_configured(): bool
    {
        return self::get_provider()->isVectorConfigured();
    }

    public static function get_option($value = null, $default = null)
    {
        $opts = is_array(self::$options) ? self::$options : [];
        if ($value !== null) {
            return $opts[$value] ?? $default;
        }

        return $opts;
    }

    public static function is_enabled(): bool
    {
        return (bool) self::$is_enabled;
    }

    public static function get_disclosure_level($post_id): string
    {
        $level = (string) get_post_meta($post_id, 'geo_ai_disclosure_level', true);
        return $level === 'none' ? '' : $level;
    }

    public function admin_bar_menu(\WP_Admin_Bar $wp_admin_bar): void
    {
        if (!self::is_enabled() || !current_user_can('edit_posts')) {
            return;
        }

        $stats            = TokenTracker::get_stats();
        $formatted_tokens = TokenTracker::format_compact($stats['total_tokens']);
        $formatted_cost   = '$' . number_format($stats['estimated_cost_usd'], $stats['estimated_cost_usd'] < 1 ? 3 : 2, '.', '');

        $wp_admin_bar->add_node([
            'id'    => 'geoopt-token-usage',
            'title' => sprintf(
                '<span class="ab-icon dashicons-chart-bar geoopt-ab-icon"></span><span class="ab-label">GEO : %s tokens (~%s)</span>',
                esc_html($formatted_tokens),
                esc_html($formatted_cost)
            ),
            'href'  => current_user_can('edit_others_posts')
                ? admin_url('tools.php?page=geo-optimizer')
                : (current_user_can('manage_options') ? admin_url('options-general.php?page=geo-optimizer-options') : false),
            'meta'  => [
                'title' => sprintf(
                    'Consommation IA cumulée : %s tokens (Entrée : %s | Sortie : %s) — Budget estimé : %s USD',
                    number_format_i18n($stats['total_tokens']),
                    number_format_i18n($stats['input_tokens']),
                    number_format_i18n($stats['output_tokens']),
                    $formatted_cost
                ),
            ],
        ]);

        $wp_admin_bar->add_node([
            'parent' => 'geoopt-token-usage',
            'id'     => 'geoopt-token-usage-details',
            'title'  => sprintf(
                'Entrée : %s tok. | Sortie : %s tok.',
                number_format_i18n($stats['input_tokens']),
                number_format_i18n($stats['output_tokens'])
            ),
        ]);

        $wp_admin_bar->add_node([
            'parent' => 'geoopt-token-usage',
            'id'     => 'geoopt-token-usage-cost',
            'title'  => sprintf(
                'Coût estimé (%s) : %s USD',
                esc_html($stats['model_label']),
                esc_html($formatted_cost)
            ),
        ]);
    }

    public function front_editor_enqueue_styles(): void
    {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) {
            return;
        }

        wp_enqueue_style(
            'geo-optimizer',
            $this->plugin_dir_url . 'public/style.css',
            [],
            GEOOPT_VERSION
        );
    }

    public function admin_enqueue_scripts(): void
    {
        global $post;

        wp_enqueue_script(
            'geo-optimizer',
            $this->plugin_dir_url . 'public/script.js',
            [],
            GEOOPT_VERSION,
            true
        );

        wp_enqueue_style(
            'geo-optimizer',
            $this->plugin_dir_url . 'public/style.css',
            [],
            GEOOPT_VERSION,
            false
        );

        wp_localize_script(
            'geo-optimizer',
            'geo_optimizer',
            [
                'ajax_url'               => admin_url('admin-ajax.php'),
                'post_id'                => ($post instanceof \WP_Post) ? $post->ID : 0,
                'nonce'                  => wp_create_nonce('geo-opt'),
                'avg_generation_seconds' => Generation::get_avg_duration(),
            ]
        );
    }

    public function add_module_type_attribute(string $tag, string $handle, string $src): string
    {
        if ($handle !== 'geo-optimizer') {
            return $tag;
        }

        if (class_exists('\WP_HTML_Tag_Processor')) {
            $processor = new \WP_HTML_Tag_Processor($tag);
            if ($processor->next_tag('script')) {
                $processor->set_attribute('type', 'module');
                return $processor->get_updated_html();
            }
        }

        return str_replace('<script ', '<script type="module" ', $tag);
    }
}
