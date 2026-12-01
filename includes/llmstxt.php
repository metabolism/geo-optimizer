<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_LLMSTXT{


    public function __construct() {

        add_action('init', [$this, 'register_llmstxt_route']);

        add_filter('query_vars', function(array $vars)
        {
            $vars[] = 'geo_llmstxt';
            return $vars;
        });

        add_action('save_post', [$this, 'flush_llmstxt_cache']);
        add_action('deleted_post', [$this, 'flush_llmstxt_cache']);

        add_action('template_redirect', [$this, 'render_llmstxt'], 1);

        register_activation_hook(__FILE__, function () {

            $this->register_llmstxt_route();
            flush_rewrite_rules();
        });

        register_deactivation_hook(__FILE__, function () {
            flush_rewrite_rules();
        });
    }

    public function register_llmstxt_route(): void
    {
        add_rewrite_rule('^llms\.txt$', 'index.php?geo_llmstxt=1', 'top');
    }

    public function flush_llmstxt_cache(): void
    {
        delete_transient('geo_opt_llmstxt_' . get_current_blog_id());
    }

    public function render_llmstxt(): void
    {
        if ((int) get_query_var('geo_llmstxt') !== 1) {
            return;
        }

        // Cache Transient de 12h (invalidé automatiquement à la sauvegarde d'un post)
        $cache_key = 'geo_opt_llmstxt_' . get_current_blog_id();
        $output    = get_transient($cache_key);

        if ($output === false) {
            $output = $this->build_llmstxt_content();
            set_transient($cache_key, $output, 12 * HOUR_IN_SECONDS);
        }

        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex'); // Évite que Google indexe le fichier brut dans ses SERPs classiques
        echo $output;
        exit;
    }

    /**
     * 3. Construction du Markdown conforme à la spec llms.txt (v2)
     */
    private function build_llmstxt_content()
    {
        $site_name = html_entity_decode(get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tagline   = html_entity_decode(get_bloginfo('description'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $base_url  = is_multisite() ? get_home_url() : get_site_url();

        $lines   = [];
        $lines[] = "# {$site_name}";
        $lines[] = '';

        if ($tagline !== '') {
            $lines[] = "> {$tagline}";
            $lines[] = '';
        }

        $lines[] = "Base URL: {$base_url}";
        $lines[] = '';

        // Récupération de tous les contenus publics ayant _geo_include_in_llmstxt = 1
        $query = new WP_Query([
            'post_type'      => get_post_types(['public' => true]),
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
                // Exclure les contenus marqués noindex dans Yoast SEO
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

        // Regroupement par Post Type (Pages, Actualités, etc.) pour structurer en sections H2
        $grouped = [];
        foreach ($query->posts as $post) {
            if (!empty($post->post_password)) {
                continue;
            }
            $grouped[$post->post_type][] = $post;
        }

        foreach ($grouped as $post_type => $posts) {
            $pt_obj   = get_post_type_object($post_type);
            $pt_label = $pt_obj->labels->name ?? ucfirst($post_type);

            $lines[] = "## {$pt_label}";
            $lines[] = '';

            foreach ($posts as $post) {
                $title = html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $url   = get_permalink($post);

                // Description : priorité à la meta description Yoast, sinon extrait WP
                $desc = get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);
                if (empty($desc)) {
                    $desc = get_the_excerpt($post);
                }
                $desc = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(html_entity_decode((string) $desc, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));

                $lines[] = $desc !== '' ? "- [{$title}]({$url}): {$desc}" : "- [{$title}]({$url})";
            }

            $lines[] = '';
        }

        // Lien optionnel vers la version complète si vous l'exposez aussi
        $lines[] = '## Optional';
        $lines[] = '';
        $lines[] = '- [Version intégrale (Markdown)](' . home_url('/llms-full.txt') . '): Corpus éditorial complet du site en un seul fichier.';

        return implode("\n", $lines) . "\n";
    }
}

new GEOOPT_LLMSTXT();
