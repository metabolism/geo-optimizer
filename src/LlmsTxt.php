<?php

namespace GeoOptimizer;

if (!defined('ABSPATH')) {
    exit;
}

class LlmsTxt
{
    public function __construct()
    {
        add_action('init', [self::class, 'register_llmstxt_route']);

        add_filter('query_vars', function (array $vars): array {
            $vars[] = 'geo_llmstxt';
            return $vars;
        });

        add_action( 'do_llmstxt', [$this, 'serve_llmstxt'] );

        add_action('save_post', [$this, 'flush_llmstxt_cache']);
        add_action('deleted_post', [$this, 'flush_llmstxt_cache']);

        // Interception directe (fonctionne même sans flush des permaliens) + fallback rewrite_rule
        add_action('parse_request', [$this, 'intercept_llmstxt_request'], 1);
        add_action('template_redirect', [$this, 'render_llmstxt'], 1);
    }

    public static function activate(): void
    {
        self::register_llmstxt_route();
        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        flush_rewrite_rules();
    }

    public static function register_llmstxt_route(): void
    {
        add_rewrite_rule('^llms\.txt$', 'index.php?geo_llmstxt=1', 'top');
    }

    public function flush_llmstxt_cache(): void
    {
        delete_transient('geo_opt_llmstxt_' . get_current_blog_id());
    }

    public function intercept_llmstxt_request(\WP $wp): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $req_uri   = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $path      = (string) parse_url($req_uri, PHP_URL_PATH);
        $target    = (string) parse_url(home_url('/llms.txt'), PHP_URL_PATH);

        if ($path !== '' && $path === $target && !is_file(ABSPATH . 'llms.txt')) {
            $this->serve_llmstxt();
            exit;
        }
    }

    public function render_llmstxt(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        if ((int) get_query_var('geo_llmstxt') !== 1) {
            return;
        }
        $this->serve_llmstxt();
        exit;
    }

    public function serve_llmstxt(): void
    {
        $cache_key = 'geo_opt_llmstxt_' . get_current_blog_id();
        $output    = get_transient($cache_key);

        if ($output === false) {
            $output = $this->build_llmstxt_content();
            set_transient($cache_key, $output, 12 * HOUR_IN_SECONDS);
        }

        if (!headers_sent()) {
            status_header(200);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Robots-Tag: noindex');
        }

        echo $output;
    }

    /**
     * Construction du Markdown conforme à la spec llms.txt (v2.1)
     */
    private function build_llmstxt_content(): string
    {
        $site_name = html_entity_decode(get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tagline   = html_entity_decode(get_bloginfo('description'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $base_url  = home_url();

        $lines   = [];
        $lines[] = "# {$site_name}";
        $lines[] = '';

        if ($tagline !== '') {
            $lines[] = "> {$tagline}";
            $lines[] = '';
        }

        $lines[] = "Base URL: {$base_url}";
        $lines[] = '';

        $post_types = Helper::get_viewable_post_types();
        if (empty($post_types)) {
            return implode("\n", $lines) . "\n";
        }

        $query = new \WP_Query([
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => ['menu_order' => 'ASC', 'title' => 'ASC'],
            'no_found_rows'  => true,
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'     => '_geo_include_in_llmstxt',
                    'value'   => '1',
                    'compare' => '=',
                ],
                [
                    'relation' => 'OR',
                    [
                        'key'     => '_yoast_wpseo_meta-robots-noindex',
                        'compare' => 'NOT EXISTS',
                    ],
                    [
                        'key'     => '_yoast_wpseo_meta-robots-noindex',
                        'value'   => '1',
                        'compare' => '!=',
                    ],
                ],
            ],
        ]);

        if (!$query->have_posts()) {
            return implode("\n", $lines) . "\n";
        }

        $grouped = [];
        foreach ($query->posts as $post) {
            if (!empty($post->post_password)) {
                continue;
            }
            $grouped[$post->post_type][] = $post;
        }

        $use_md_urls = !empty(Plugin::get_option('enable_markdown_negotiation', 1));

        foreach ($grouped as $post_type => $posts) {
            $pt_obj   = get_post_type_object($post_type);
            $pt_label = $pt_obj->labels->name ?? ucfirst($post_type);

            $lines[] = "## {$pt_label}";
            $lines[] = '';

            foreach ($posts as $post) {
                $url   = $use_md_urls ? get_md_permalink($post) : get_permalink($post);
                $title = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

                $desc = (string) get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);
                if ($desc === '' && !empty($post->post_excerpt)) {
                    $desc = $post->post_excerpt;
                }
                $desc = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($desc), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

                if ($desc !== '') {
                    $lines[] = sprintf('- [%s](%s): %s', $title, esc_url_raw($url), $desc);
                } else {
                    $lines[] = sprintf('- [%s](%s)', $title, esc_url_raw($url));
                }
            }

            $lines[] = '';
        }

        return implode("\n", $lines) . "\n";
    }
}
