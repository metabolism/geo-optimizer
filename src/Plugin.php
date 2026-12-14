<?php

namespace GeoOptimizer;

use GeoOptimizer\Provider\AwsProvider;
use GeoOptimizer\Provider\ProviderInterface;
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

    /**
     * Instancie et enregistre l'ensemble des modules du plugin selon le contexte (Front / Admin / CLI).
     */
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

        // Modules communs (Front, Admin, AJAX & WP-CLI)
        $service_classes = [
            VectorIndexer::class,
            Generation::class,
            Review::class,
            Schema::class,
            LlmsTxt::class,
            Media::class,
        ];

        // Module exclusivement Front-Office
        if (!is_admin()) {
            $service_classes[] = MarkdownNegotiation::class;
        }

        // Modules exclusivement Back-Office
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
     * Récupère l'instance d'un service actif (ou l'instancie à la demande).
     *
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
     * Factory centralisée pour instancier le provider actif (extensible via filtre).
     */
    public static function get_provider(): ProviderInterface
    {
        if (self::$provider === null) {
            $provider       = apply_filters('geoopt_provider_instance', null, self::$options);
            self::$provider = ($provider instanceof ProviderInterface) ? $provider : new AwsProvider();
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

    /**
     * Affiche dans la barre d'administration WordPress (éditeurs & administrateurs)
     * le volume de tokens consommés et le budget estimé en USD ($).
     */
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

    /**
     * Charge public/script.js comme ES Module (import/export natifs sans jQuery).
     */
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
