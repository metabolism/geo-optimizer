<?php

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('get_md_permalink')) {
    /**
     * Retourne l'URL de la version Markdown (.md) d'un contenu WordPress.
     *
     * @param int|\WP_Post $post ID du post ou objet WP_Post (défaut : post global courant).
     * @return string
     */
    function get_md_permalink($post = 0): string
    {
        return \GeoOptimizer\MarkdownNegotiation::get_md_permalink($post);
    }
}

if (!function_exists('get_the_md_content')) {
    /**
     * Retourne la version Markdown (.md) d'un contenu WordPress.
     *
     * @param int|\WP_Post $post ID du post ou objet WP_Post (défaut : post global courant).
     * @return string
     */
    function get_the_md_content($post = 0): string
    {
        return \GeoOptimizer\MarkdownNegotiation::render_post_markdown($post);
    }
}

if (!function_exists('get_geo_evaluation')) {
    /**
     * Retourne l'évaluation GEO consolidée d'un post WordPress.
     *
     * @param int $post_id
     * @return array
     */
    function get_geo_evaluation($post_id): array
    {
        return \GeoOptimizer\Service\Evaluation::get($post_id);
    }
}
