<?php

if (!function_exists('get_md_permalink')) {
    /**
     * Retourne l'URL de la version Markdown (.md) d'un contenu WordPress.
     *
     * @param int|\WP_Post $post ID du post ou objet WP_Post (défaut : post global courant).
     * @return string
     */
    function get_md_permalink($post = 0): string
    {
        return GEOOPT_Helper::get_md_permalink($post);
    }
}
