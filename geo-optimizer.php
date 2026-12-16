<?php
/**
 * Plugin Name: GEO Optimizer
 * Description: Adaptateur WordPress léger pour GEO Optimizer Core (Résumé synthétique, FAQ, détection des divergences, llms.txt et exposition Markdown).
 * Version: 0.4.0
 * Requires PHP: 8.2
 * Author: Jérome Barbato
 * License: GPLv3 or later
 * Text Domain: geo-optimizer
 */

use GeoOptimizer\LlmsTxt;
use GeoOptimizer\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

define('GEOOPT_VERSION', '0.4.0');

if (!defined('GEOOPT_DEBUG')) {
    define('GEOOPT_DEBUG', false);
}

if (!defined('GEOOPT_FILE')) {
    define('GEOOPT_FILE', __FILE__);
}

if (!defined('GEOOPT_DIR')) {
    define('GEOOPT_DIR', __DIR__);
}

// 1. Chargement de l'autoloader local uniquement en installation standalone (hors projet Composer/Symfony)
if (
    !class_exists(Plugin::class)
    && !class_exists(\GeoOptimizer\Core\Config\GeoConfig::class)
    && is_file(GEOOPT_DIR . '/vendor/autoload.php')
) {
    require_once GEOOPT_DIR . '/vendor/autoload.php';
}

require_once GEOOPT_DIR . '/src/functions.php';

// 2. Hooks de cycle de vie WordPress
register_activation_hook(GEOOPT_FILE, [LlmsTxt::class, 'activate']);
register_deactivation_hook(GEOOPT_FILE, [LlmsTxt::class, 'deactivate']);

// 3. Démarrage de l'application
add_action('plugins_loaded', static function (): void {
    Plugin::instance()->boot();
});
