<?php
/**
 * Plugin Name: GEO Optimizer
 * Description: Optimisation GEO & SEO avec VectorDB (Résumé synthétique, FAQ, détection des divergences, llms.txt et exposition Markdown).
 * Version: 0.3.0
 * Requires PHP: 8.1
 * Author: Jérome Barbato
 * License: GPLv3 or later
 * Text Domain: geo-optimizer
 */

use GeoOptimizer\LlmsTxt;
use GeoOptimizer\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

define('GEOOPT_VERSION', '0.2.0');

if (!defined('GEOOPT_DEBUG')) {
    define('GEOOPT_DEBUG', false);
}

if (!defined('GEOOPT_FILE')) {
    define('GEOOPT_FILE', __FILE__);
}

if (!defined('GEOOPT_DIR')) {
    define('GEOOPT_DIR', __DIR__);
}

// 1. Chargement de l'autoloader Composer (dépendances vendor + PSR-4 GeoOptimizer\)
if (!class_exists(Plugin::class) && is_file(GEOOPT_DIR . '/vendor/autoload.php')) {
    require_once GEOOPT_DIR . '/vendor/autoload.php';
}

require_once GEOOPT_DIR . '/src/functions.php';

// 3. Hooks de cycle de vie WordPress (exécutés avant plugins_loaded)
register_activation_hook(GEOOPT_FILE, [LlmsTxt::class, 'activate']);
register_deactivation_hook(GEOOPT_FILE, [LlmsTxt::class, 'deactivate']);

// 4. Démarrage de l'application
add_action('plugins_loaded', static function (): void {
    Plugin::instance()->boot();
});
