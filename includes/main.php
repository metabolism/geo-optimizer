<?php

if (!defined('ABSPATH')) exit;

class GEOOPT
{
    public $version = GEOOPT_VERSION;
    private $plugin_dir_path;
    private $plugin_dir_url;

    private static $options;
    private static $is_enabled;
    private static ?GEOOPT_Provider $provider = null;

    public function __construct()
    {
        self::$options    = get_option('geoopt_settings');
        self::$is_enabled = get_option('geoopt_enabled');

        $this->loadAll();

        $this->plugin_dir_path = plugin_dir_path(GEOOPT_FILE);
        $this->plugin_dir_url  = plugin_dir_url(GEOOPT_FILE);

        add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);
        add_action('wp_enqueue_scripts', [$this, 'front_editor_enqueue_styles']);
        add_action('admin_bar_menu', [$this, 'admin_bar_menu'], 90);
    }

    /**
     * Factory centralisée pour instancier le provider actif (extensible via filtre).
     */
    public static function get_provider(): GEOOPT_Provider
    {
        if (is_null(self::$provider)) {
            $provider       = apply_filters('geoopt_provider_instance', null, self::$options);
            self::$provider = ($provider instanceof GEOOPT_Provider) ? $provider : new GEOOPT_AWS_Provider();
        }
        return self::$provider;
    }

    /**
     * @param string|null $value
     * @param mixed $default
     * @return mixed
     */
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

    /**
     * Retourne le niveau de transparence IA déclaré sur le post ('' si non spécifié).
     */
    public static function get_disclosure_level($post_id): string
    {
        $level = (string) get_post_meta($post_id, 'geo_ai_disclosure_level', true);
        return $level === 'none' ? '' : $level;
    }

    public function loadAll(): void
    {
        include GEOOPT_DIR . '/includes/provider/provider.php';
        include GEOOPT_DIR . '/includes/provider/aws.php';

        include GEOOPT_DIR . '/includes/service/vectorindexer.php';

        include GEOOPT_DIR . '/includes/helper.php';
        include GEOOPT_DIR . '/includes/global.php';
        include GEOOPT_DIR . '/includes/settings.php';
        include GEOOPT_DIR . '/includes/tools.php';
        include GEOOPT_DIR . '/includes/metabox.php';
        include GEOOPT_DIR . '/includes/generation.php';
        include GEOOPT_DIR . '/includes/review.php';
        include GEOOPT_DIR . '/includes/listing.php';
        include GEOOPT_DIR . '/includes/schema.php';
        include GEOOPT_DIR . '/includes/post.php';
        include GEOOPT_DIR . '/includes/llmstxt.php';
        include GEOOPT_DIR . '/includes/markdown-negotiation.php';
        include GEOOPT_DIR . '/includes/media.php';
    }

    /**
     * Affiche dans la barre d'administration WordPress (éditeurs & administrateurs)
     * le volume de tokens consommés et le budget estimé en USD ($).
     */
    public function admin_bar_menu(\WP_Admin_Bar $wp_admin_bar): void
    {
        if (!self::is_enabled() || !current_user_can('edit_posts')) {
            return;
        }

        $stats            = GEOOPT_Helper::get_token_usage_stats();
        $formatted_tokens = GEOOPT_Helper::format_compact_number($stats['total_tokens']);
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

    /**
     * Charge la feuille de style légère en front uniquement pour les éditeurs connectés
     * (icône Admin Bar et encadré d'aperçu des blocs en attente de relecture).
     */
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

    /**
     * Enqueue admin assets
     */
    public function admin_enqueue_scripts(): void
    {
        global $post;

        wp_enqueue_script(
            'geo-optimizer',
            $this->plugin_dir_url . 'public/script.js',
            ['jquery'],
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
                'ajax_url' => admin_url('admin-ajax.php'),
                'post_id'  => ($post instanceof \WP_Post) ? $post->ID : 0,
                'nonce'    => wp_create_nonce('geo-opt'),
            ]
        );
    }
}
