<?php

namespace GeoOptimizer;

if (!defined('ABSPATH')) {
    exit;
}

class Helper
{
    /**
     * Retourne la liste de tous les post_types publics ayant une URL visible en front-office (hors attachments).
     */
    public static function get_viewable_post_types(): array
    {
        $types = get_post_types(['public' => true], 'names');
        unset($types['attachment']);

        if (function_exists('is_post_type_viewable')) {
            $types = array_filter($types, 'is_post_type_viewable');
        }

        return array_values($types);
    }

    /**
     * Chiffre une chaîne en AES-256-CBC via les sels natifs WordPress.
     */
    public static function encrypt_secret($plaintext): string
    {
        if (empty($plaintext)) {
            return '';
        }

        $key       = hash('sha256', LOGGED_IN_KEY . LOGGED_IN_SALT, true);
        $iv_length = openssl_cipher_iv_length('aes-256-cbc');
        $iv        = openssl_random_pseudo_bytes($iv_length);

        $encrypted = openssl_encrypt((string) $plaintext, 'aes-256-cbc', $key, 0, $iv);
        if ($encrypted === false) {
            return '';
        }

        return base64_encode($iv . '::' . $encrypted);
    }

    /**
     * Déchiffre une chaîne chiffrée avec encrypt_secret().
     */
    public static function decrypt_secret($cipher_data): string
    {
        if (empty($cipher_data)) {
            return '';
        }

        $decoded = base64_decode((string) $cipher_data, true);
        if ($decoded === false || strpos($decoded, '::') === false) {
            return '';
        }

        [$iv, $encrypted] = explode('::', $decoded, 2);
        $key              = hash('sha256', LOGGED_IN_KEY . LOGGED_IN_SALT, true);
        $decrypted        = openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);

        return $decrypted !== false ? $decrypted : '';
    }

    /**
     * Charge un template de prompt depuis prompt/<name>.txt et injecte ses variables.
     */
    public static function get_prompt(string $name, array $data): string
    {
        $file = GEOOPT_DIR . '/prompt/' . $name . '.txt';
        if (!is_file($file)) {
            return '';
        }

        $prompt = (string) file_get_contents($file);

        foreach ($data as $key => $value) {
            $prompt = str_replace('{' . $key . '}', (string) $value, $prompt);
        }

        return $prompt;
    }

    /**
     * Détecte le code langue ISO à 2 lettres d'un post (compatible WPML, Polylang et locale WP).
     */
    public static function get_post_language(int $post_id = 0): string
    {
        $lang = '';

        if ($post_id > 0 && has_filter('wpml_post_language_details')) {
            $details = apply_filters('wpml_post_language_details', null, $post_id);
            if (is_array($details) && !empty($details['language_code'])) {
                $lang = $details['language_code'];
            }
        }

        if ($lang === '' && $post_id > 0 && function_exists('pll_get_post_language')) {
            $pll = pll_get_post_language($post_id, 'slug');
            if (!empty($pll)) {
                $lang = $pll;
            }
        }

        if ($lang === '') {
            $locale = get_locale();
            $lang   = explode('_', str_replace('-', '_', $locale))[0] ?? 'fr';
        }

        return strtolower(substr(trim($lang), 0, 2)) ?: 'fr';
    }

    /**
     * Réécrit optionnellement le domaine local vers le domaine de production pour les métadonnées/requêtes KB.
     */
    public static function normalize_prod_url(string $url): string
    {
        $prod_host = trim((string) Plugin::get_option('prod_host', ''));
        if ($prod_host !== '') {
            $prod_host    = preg_replace('#^https?://#', '', rtrim($prod_host, '/'));
            $prod_domain  = explode('/', (string) $prod_host)[0];
            $current_host = wp_parse_url(home_url(), PHP_URL_HOST);

            if ($current_host && $prod_domain !== '' && $current_host !== $prod_domain) {
                $url = (string) preg_replace(
                    '#^(https?://)' . preg_quote((string) $current_host, '#') . '(?=[:/]|$)#i',
                    '$1' . $prod_domain,
                    $url,
                    1
                );
            }
        }
        return $url;
    }
}
