<?php

namespace GeoOptimizer;

use GeoOptimizer\Service\ContentExtractor;
use GeoOptimizer\Service\Evaluation;
use GeoOptimizer\Service\VectorIndexer;

if (!defined('ABSPATH')) {
    exit;
}

class MarkdownNegotiation
{
    private ?\WP_Post $matched_md_post = null;

    public function __construct()
    {
        if (is_admin()) {
            return;
        }

        // 1. Interception amont des URLs en *.md (avant que WP ne renvoie une 404)
        add_action('parse_request', [$this, 'intercept_md_extension'], 1);

        // 2. Négociation HTTP (Accept: text/markdown) + Headers Link sur les pages HTML
        add_action('template_redirect', [$this, 'handle_request'], 5);

        // 3. Balise <link rel="alternate" type="text/markdown" href="...md"> (suivie par les crawlers SSG et IA)
        add_action('wp_head', [$this, 'output_head_alternate_link'], 5);
    }

    public static function is_feature_enabled(): bool
    {
        return !empty(Plugin::get_option('enable_markdown_negotiation', 1));
    }

    /**
     * Génère l'URL de la version Markdown (.md) d'un contenu WordPress.
     */
    public static function get_permalink($post = 0): string
    {
        $post = get_post($post);
        if (!($post instanceof \WP_Post)) {
            return '';
        }

        $permalink = get_permalink($post);

        if (!$permalink) {
            return '';
        }

        // Fallback si les permaliens "en dur" ne sont pas activés (?p=123 ou ?page_id=123)
        if (str_contains($permalink, '?')) {
            $md_url = add_query_arg('format', 'markdown', $permalink);
            return (string) apply_filters('geoopt_md_permalink', $md_url, $post, $permalink);
        }

        $home_untrailed = untrailingslashit(home_url());
        $perm_untrailed = untrailingslashit($permalink);

        if (self::is_front_page_post($post, $perm_untrailed, $home_untrailed)) {
            $md_url = $perm_untrailed . '/index.md';
        } elseif (str_ends_with($perm_untrailed, '.html')) {
            $md_url = substr($perm_untrailed, 0, -5) . '.md';
        } else {
            $md_url = $perm_untrailed . '.md';
        }

        return (string) apply_filters('geoopt_md_permalink', $md_url, $post, $permalink);
    }

    /**
     * Vérifie qu'un post a le droit d'être exposé en Markdown public.
     * S'applique à TOUS les contenus publics indexables du site (même non cochés dans les réglages sidebar IA).
     */
    public static function is_post_eligible(?\WP_Post $post): bool
    {
        if (!$post || !self::is_feature_enabled()) {
            return false;
        }

        if (!VectorIndexer::is_publicly_indexable($post)) {
            return false;
        }

        return (bool) apply_filters('geoopt_is_markdown_eligible', true, $post);
    }

    /**
     * Génère le document Markdown complet (frontmatter YAML + corps avec liens conservés) pour un post donné.
     */
    public static function render_post_markdown(\WP_Post $post): string
    {
        $canonical_url = (string) get_permalink($post->ID);
        $body_md       = ContentExtractor::get_clean_markdown($post, true, true);

        return self::build_markdown_document($post, $canonical_url, $body_md);
    }

    /**
     * Intercepte toute requête se terminant par .md et résout le WP_Post correspondant.
     */
    public function intercept_md_extension(\WP $wp): void
    {
        if (!self::is_feature_enabled()) {
            return;
        }

        $req_uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $path    = (string) parse_url($req_uri, PHP_URL_PATH);

        if ($path === '' || !str_ends_with(strtolower($path), '.md')) {
            return;
        }

        $home_path = (string) parse_url(home_url('/'), PHP_URL_PATH);
        $base_trim = rtrim($home_path, '/');
        $rel_path  = $base_trim !== '' && str_starts_with($path, $base_trim . '/')
            ? substr($path, strlen($base_trim) + 1)
            : ltrim($path, '/');
        $rel_path  = rawurldecode($rel_path);

        // Ne jamais intercepter un vrai fichier physique existant sur le disque (ex: README.md)
        if ($rel_path !== '' && !str_contains($rel_path, '..') && is_file(ABSPATH . $rel_path)) {
            return;
        }

        $post = null;

        // Résolution de la page d'accueil (/index.md ou /fr/index.md)
        if ($rel_path === 'index.md' || preg_match('#^([a-z]{2}(?:-[a-z]{2})?)/index\.md$#i', $rel_path, $m)) {
            $lang_slug   = $m[1] ?? '';
            $lang_prefix = $lang_slug !== '' ? '/' . $lang_slug . '/' : '/';
            $resolved_id = url_to_postid(home_url($lang_prefix));

            if ($resolved_id > 0) {
                $post = get_post($resolved_id);
            } else {
                $front_id = (int) get_option('page_on_front');
                if ($front_id > 0 && $lang_slug !== '') {
                    if (function_exists('pll_get_post')) {
                        $tr_id = (int) pll_get_post($front_id, $lang_slug);
                        if ($tr_id > 0) {
                            $front_id = $tr_id;
                        }
                    } elseif (has_filter('wpml_object_id')) {
                        $tr_id = (int) apply_filters('wpml_object_id', $front_id, get_post_type($front_id) ?: 'page', false, $lang_slug);
                        if ($tr_id > 0) {
                            $front_id = $tr_id;
                        }
                    }
                }
                $post = $front_id > 0 ? get_post($front_id) : null;
            }
        } else {
            // On retire ".md" pour retrouver l'URL canonique WordPress
            $clean_rel   = substr($rel_path, 0, -3);
            $resolved_id = url_to_postid(home_url('/' . $clean_rel . '/'));

            if ($resolved_id <= 0) {
                $resolved_id = url_to_postid(home_url('/' . $clean_rel));
            }

            if ($resolved_id > 0) {
                $post = get_post($resolved_id);
            } else {
                $viewable_types = Helper::get_viewable_post_types();
                $found          = get_page_by_path($clean_rel, OBJECT, $viewable_types);
                if (!($found instanceof \WP_Post) && str_contains($clean_rel, '/')) {
                    $without_lang = preg_replace('#^[a-z]{2}(?:-[a-z]{2})?/#i', '', $clean_rel);
                    if ($without_lang && $without_lang !== $clean_rel) {
                        $found = get_page_by_path($without_lang, OBJECT, $viewable_types);
                    }
                }
                $post = ($found instanceof \WP_Post) ? $found : null;
            }
        }

        if ($post instanceof \WP_Post && self::is_post_eligible($post)) {
            $this->matched_md_post = $post;
            $this->serve_markdown($post);
        }
    }

    /**
     * Ajoute <link rel="alternate" type="text/markdown" href=".../page.md"> dans le <head>.
     */
    public function output_head_alternate_link(): void
    {
        if (!is_singular()) {
            return;
        }

        $post = get_queried_object();
        if (!($post instanceof \WP_Post) || !self::is_post_eligible($post)) {
            return;
        }

        $md_url = self::get_permalink($post);
        if ($md_url === '') {
            return;
        }

        printf(
            '<link rel="alternate" type="text/markdown" title="%s (Markdown)" href="%s" />' . "\n",
            esc_attr(wp_strip_all_tags(get_the_title($post))),
            esc_url($md_url)
        );
    }

    /**
     * Gère les requêtes sur l'URL normale : négociation HTTP Accept: text/markdown
     * ou ajout des en-têtes HTTP Link de découverte.
     */
    public function handle_request(): void
    {
        if ($this->matched_md_post instanceof \WP_Post) {
            $this->serve_markdown($this->matched_md_post);
        }

        if (!is_singular()) {
            return;
        }

        $post = get_queried_object();
        if (!($post instanceof \WP_Post) || !self::is_post_eligible($post)) {
            return;
        }

        $markdown_url   = self::get_permalink($post);
        $llms_txt_url   = home_url('/llms.txt');
        $explicit_query = isset($_GET['format']) && strtolower(sanitize_key(wp_unslash($_GET['format']))) === 'markdown';
        $accept_header  = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        $wants_markdown = $explicit_query || $this->client_prefers_markdown($accept_header);

        if (!headers_sent()) {
            header('Vary: Accept', false);
        }

        if (!$wants_markdown) {
            if (!headers_sent() && $markdown_url !== '') {
                header(sprintf(
                    'Link: <%s>; rel="alternate"; type="text/markdown", <%s>; rel="describedby"',
                    esc_url_raw($markdown_url),
                    esc_url_raw($llms_txt_url)
                ), false);
            }
            return;
        }

        $this->serve_markdown($post);
    }

    /**
     * Émet la réponse HTTP text/markdown complète et stoppe l'exécution.
     */
    private function serve_markdown(\WP_Post $post): never
    {
        $canonical_url = (string) get_permalink($post->ID);
        $llms_txt_url  = home_url('/llms.txt');
        $output        = self::render_post_markdown($post);

        if (!headers_sent()) {
            status_header(200);
            header('Content-Type: text/markdown; charset=UTF-8');
            header('X-Robots-Tag: noindex, follow');
            header(sprintf(
                'Link: <%s>; rel="canonical", <%s>; rel="describedby"',
                esc_url_raw($canonical_url),
                esc_url_raw($llms_txt_url)
            ), false);
            header('X-Content-Type-Options: nosniff');
        }

        echo $output;
        exit;
    }

    private function client_prefers_markdown(string $accept): bool
    {
        if ($accept === '' || (!str_contains($accept, 'text/markdown') && !str_contains($accept, 'text/x-markdown'))) {
            return false;
        }

        $md_q   = 0.0;
        $html_q = 0.0;

        foreach (explode(',', strtolower($accept)) as $part) {
            $segments = array_map('trim', explode(';', trim($part)));
            $mime     = $segments[0] ?? '';
            $q        = 1.0;

            foreach (array_slice($segments, 1) as $param) {
                if (str_starts_with($param, 'q=')) {
                    $q = max(0.0, min(1.0, (float) substr($param, 2)));
                }
            }

            if ($mime === 'text/markdown' || $mime === 'text/x-markdown') {
                $md_q = max($md_q, $q);
            } elseif ($mime === 'text/html' || $mime === 'application/xhtml+xml') {
                $html_q = max($html_q, $q);
            }
        }

        return $md_q > 0.0 && $md_q >= $html_q;
    }

    private static function build_markdown_document(\WP_Post $post, string $canonical_url, string $body_md): string
    {
        $title      = html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $site_name  = html_entity_decode(wp_strip_all_tags(get_bloginfo('name')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lang       = Helper::get_post_language($post->ID);
        $published  = (string) get_post_time('c', true, $post);
        $modified   = (string) get_post_modified_time('c', true, $post);
        $disclosure = Plugin::get_disclosure_level($post->ID);

        $summary = (string) get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);
        if ($summary === '' && !empty($post->post_excerpt)) {
            $summary = $post->post_excerpt;
        }
        $summary = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($summary), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $meta = [
            'title'         => $title,
            'canonical_url' => esc_url_raw($canonical_url),
            'publisher'     => $site_name,
            'language'      => $lang,
            'published_at'  => $published,
            'updated_at'    => $modified,
        ];

        $eval = Evaluation::get($post->ID);
        if (empty($eval['needs_review']) && !empty($eval['validated_at'])) {
            $meta['last_verified'] = $eval['validated_at'];
        }

        if ($summary !== '') {
            $meta['summary'] = $summary;
        }

        if ($disclosure !== '' && $disclosure !== 'none') {
            $meta['ai_disclosure'] = $disclosure;
        }

        /**
         * Permet aux thèmes/projets d'enrichir le frontmatter (ex: entity_type, price_range, siren via ACF).
         */
        $meta = (array) apply_filters('geoopt_markdown_frontmatter', $meta, $post);

        $frontmatter = ['---'];
        foreach ($meta as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $clean_key = preg_replace('/[^a-z0-9_]/i', '_', (string) $key);
            if (is_scalar($value)) {
                $frontmatter[] = sprintf('%s: "%s"', $clean_key, addcslashes((string) $value, '"\\'));
            }
        }
        $frontmatter[] = '---';

        $body_md = trim((string) apply_filters('geoopt_markdown_document_body', $body_md, $post, $meta));

        $heading_prefix = (!str_starts_with(ltrim($body_md), '# ') && $title !== '')
            ? '# ' . $title . "\n\n"
            : '';

        $document = implode("\n", $frontmatter) . "\n\n" . $heading_prefix . $body_md . "\n";

        return (string) apply_filters('geoopt_markdown_document', $document, $post, $meta);
    }

    /**
     * Détermine si le post correspond à la page d'accueil (y compris ses traductions Polylang/WPML)
     * sans confondre un slug court (ex: /rh/) avec une racine de langue (/fr/).
     */
    private static function is_front_page_post(\WP_Post $post, string $perm_untrailed, string $home_untrailed): bool
    {
        if ($perm_untrailed === $home_untrailed) {
            return true;
        }

        $front_id = (int) get_option('page_on_front');
        if ($front_id <= 0) {
            return false;
        }

        if ($post->ID === $front_id) {
            return true;
        }

        if (function_exists('pll_get_post_translations')) {
            $translations = pll_get_post_translations($front_id);
            if (is_array($translations) && in_array($post->ID, array_map('intval', $translations), true)) {
                return true;
            }
        }

        if (has_filter('wpml_object_id')) {
            $lang     = Helper::get_post_language($post->ID);
            $tr_front = (int) apply_filters('wpml_object_id', $front_id, get_post_type($front_id) ?: 'page', false, $lang);
            if ($tr_front > 0 && $tr_front === $post->ID) {
                return true;
            }
        }

        return false;
    }
}
