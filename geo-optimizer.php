<?php
/**
 * Plugin Name: GEO Optimizer
 * Description: Optimisation GEO & SEO avec VectorDB (Résumé synthétique, FAQ, détection des divergences, llms.txt et exposition Markdown).
 * Version: 0.1.0
 * Author: Jérome Barbato
 * License: GPLv3 or later
 * Text Domain: geo-optimizer
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GEOOPT_VERSION', '0.1.0');

if (!defined('GEOOPT_DEBUG')) {
    define('GEOOPT_DEBUG', false);
}

if (!defined('GEOOPT_FILE')) {
    define('GEOOPT_FILE', __FILE__);
}

if (!defined('GEOOPT_DIR')) {
    define('GEOOPT_DIR', dirname(__FILE__));
}

include GEOOPT_DIR . '/includes/main.php';

if (!function_exists('get_geo_evaluation')) {
    function get_geo_evaluation($post_id)
    {
        return GEOOPT_Helper::get_geo_evaluation($post_id);
    }
}

register_activation_hook(GEOOPT_FILE, ['GEOOPT_LLMSTXT', 'activate']);
register_deactivation_hook(GEOOPT_FILE, ['GEOOPT_LLMSTXT', 'deactivate']);

add_action('plugins_loaded', function () {
    new GEOOPT();
});
