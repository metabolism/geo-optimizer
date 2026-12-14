<?php

if (!defined('ABSPATH')) exit;

use League\HTMLToMarkdown\HtmlConverter;

class GEOOPT_Helper
{
    private static bool $rendering_export = false;

    public const XPATH_EXCLUDED_NODES =
        // 1. Balises HTML techniques, médias et formulaires
        '//script | //style | //svg | //canvas | //img | //video | //audio | //source | //track | ' .
        '//form | //button | //select | //datalist | //output | //dialog | //nav | //picture | //iframe | //object | //embed | //noscript | ' .
        // 2. Rôles WAI-ARIA purement UI / navigation / messages système
        '//*[@role="tablist"] | //*[@role="toolbar"] | //*[@role="menubar"] | //*[@role="menu"] | ' .
        '//*[@role="navigation"] | //*[@role="search"] | //*[@role="dialog"] | //*[@role="alertdialog"] | ' .
        '//*[@role="status"] | //*[@role="alert"] | //*[@role="tooltip"] | //*[@role="progressbar"] | //*[@role="scrollbar"] | //*[@role="timer"] | ' .
        // 3. Attributs de masquage & exclusion SEO / IA
        '//*[@aria-hidden="true"] | //*[@hidden] | //*[@inert] | //*[@data-llm-ignore] | //*[@data-nosnippet] | ' .
        // 4. Classes utilitaires lecteur d'écran / exclusion
        '//*[contains(concat(" ", normalize-space(@class), " "), " sr-only ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " visually-hidden ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " llm-ignore ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " no-index ")]';

    /**
     * Indique si le plugin est en train de rendre les blocs pour un export propre (Markdown / VectorDB / Audit).
     */
    public static function is_rendering_export(): bool
    {
        return self::$rendering_export;
    }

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
     * Génère l'URL de la version Markdown (.md) d'un contenu WordPress.
     */
    public static function get_md_permalink($post = 0): string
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

        // Cas de la page d'accueil (ex: https://site.com/ -> https://site.com/index.md)
        // Gère aussi les racines de langues Polylang/WPML (ex: https://site.com/fr/ -> https://site.com/fr/index.md)
        $front_id = (int) get_option('page_on_front');
        $is_front = ($perm_untrailed === $home_untrailed)
            || ($front_id > 0 && preg_match('#^' . preg_quote($home_untrailed, '#') . '/[a-z]{2}(?:-[a-z]{2})?$#i', $perm_untrailed));

        if ($is_front) {
            $md_url = $perm_untrailed . '/index.md';
        } elseif (str_ends_with($perm_untrailed, '.html')) {
            $md_url = substr($perm_untrailed, 0, -5) . '.md';
        } else {
            $md_url = $perm_untrailed . '.md';
        }

        return (string) apply_filters('geoopt_md_permalink', $md_url, $post, $permalink);
    }

    /**
     * Chiffre une chaîne en AES-256-CBC via les sels natifs WordPress.
     */
    public static function encrypt_secret($plaintext)
    {
        if (empty($plaintext)) {
            return '';
        }

        $key       = hash('sha256', LOGGED_IN_KEY . LOGGED_IN_SALT, true);
        $iv_length = openssl_cipher_iv_length('aes-256-cbc');
        $iv        = openssl_random_pseudo_bytes($iv_length);

        $encrypted = openssl_encrypt($plaintext, 'aes-256-cbc', $key, 0, $iv);
        if ($encrypted === false) {
            return '';
        }

        return base64_encode($iv . '::' . $encrypted);
    }

    /**
     * Déchiffre une chaîne chiffrée avec encrypt_secret.
     */
    public static function decrypt_secret($cipher_data)
    {
        if (empty($cipher_data)) {
            return '';
        }

        $decoded = base64_decode($cipher_data, true);
        if ($decoded === false || strpos($decoded, '::') === false) {
            return '';
        }

        list($iv, $encrypted) = explode('::', $decoded, 2);
        $key = hash('sha256', LOGGED_IN_KEY . LOGGED_IN_SALT, true);

        return openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
    }

    /**
     * @param int $post_id
     * @return array
     */
    public static function get_geo_evaluation($post_id): array
    {
        $eval = maybe_unserialize(get_post_meta($post_id, 'geoopt_eval', true));

        if (!is_array($eval)) {
            $eval = [];
        }

        $eval = array_merge([
            'has_summary'        => false,
            'has_faq'            => false,
            'is_outdated'        => false,
            'last_generated'     => false,
            'validated_at'       => '',
            'needs_review'       => false,
            'has_discrepancy'    => false,
            'discrepancy_txt'    => '',
            'choices'            => '',
            'has_seo_title'      => false,
            'has_seo_metadesc'   => false,
            'include_in_llmstxt' => false,
            'model'              => '',
            'provider'           => '',
        ], $eval);

        $eval['score'] = self::get_geo_score($eval);

        return $eval;
    }

    /**
     * @param int $post_id
     * @param array $data
     * @return array
     */
    public static function set_geo_evaluation($post_id, $data): array
    {
        $eval = self::get_geo_evaluation($post_id);
        $eval = array_merge($eval, $data);

        update_post_meta($post_id, 'geoopt_eval', $eval);

        return $eval;
    }

    public static function get_geo_score($eval)
    {
        $score = 0;
        $point = 100 / 7;

        if ($eval['has_summary'])      $score += $point;
        if ($eval['has_faq'])          $score += $point;
        if (!$eval['has_discrepancy']) $score += $point;
        if (!$eval['is_outdated'])     $score += $point;
        if (!$eval['needs_review'])    $score += $point;
        if ($eval['has_seo_title'])    $score += $point;
        if ($eval['has_seo_metadesc']) $score += $point;

        return $score;
    }

    /**
     * @param array $eval
     * @return array
     */
    public static function get_issues($eval): array
    {
        $issues = [];

        if (!$eval['has_summary'])      $issues[] = 'bloc résumé manquant';
        if (!$eval['has_faq'])          $issues[] = 'bloc FAQ manquant';
        if ($eval['has_discrepancy'])   $issues[] = 'divergences détectées';
        if ($eval['is_outdated'])       $issues[] = "n'est plus à jour";
        if ($eval['needs_review'])      $issues[] = 'a besoin de relecture';
        if (!$eval['has_seo_title'])    $issues[] = "n'a pas de titre SEO";
        if (!$eval['has_seo_metadesc']) $issues[] = "n'a pas de description SEO";

        return $issues;
    }

    /**
     * @param float|int $score
     * @return string
     */
    public static function get_color_code($score): string
    {
        if (!$score) {
            return 'grey';
        }

        if (round((float) $score) >= 100) {
            return 'green';
        }

        if ($score > 50) {
            return 'orange';
        }

        return 'red';
    }

    private static function geo_opt_get_block_field_key($block_name, $field_name, $subfield_name = null)
    {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return null;
        }

        $groups = acf_get_field_groups([
            'block' => $block_name,
        ]);

        if (empty($groups)) {
            return null;
        }

        foreach ($groups as $group) {
            $fields = acf_get_fields($group['key']);
            if (empty($fields)) {
                continue;
            }

            foreach ($fields as $field) {
                if ($field['name'] === $field_name) {
                    if (!empty($subfield_name) && !empty($field['sub_fields'])) {
                        foreach ($field['sub_fields'] as $sub_field) {
                            if ($sub_field['name'] === $subfield_name) {
                                return $sub_field['key'];
                            }
                        }
                    }
                    return $field['key'];
                }
            }
        }

        return null;
    }

    private static function insert_block(&$post, $block_name, $block_data, $position = 1): void
    {
        if (empty($block_name)) {
            return;
        }

        foreach ($block_data as $name => $value) {
            if (str_starts_with((string) $name, '_')) {
                continue;
            }
            $key = self::geo_opt_get_block_field_key($block_name, $name);
            if ($key) {
                $block_data['_' . $name] = $key;
            }
        }

        $new_block = [
            'blockName'    => $block_name,
            'attrs'        => [
                'name'      => $block_name,
                'data'      => $block_data,
                'className' => 'is-pending-review',
                'mode'      => 'preview',
            ],
            'innerBlocks'  => [],
            'innerHTML'    => '',
            'innerContent' => [],
        ];

        global $wpdb;
        $fresh_content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post->ID));
        if ($fresh_content === '') {
            $fresh_content = $post->post_content;
        }

        $existing_blocks = parse_blocks($fresh_content);

        $filtered_blocks = array_values(array_filter($existing_blocks, function ($block) use ($block_name) {
            if (empty($block['blockName']) && trim($block['innerHTML'] ?? '') === '') {
                return false;
            }
            return ($block['blockName'] ?? '') !== $block_name;
        }));

        $pos   = (int) $position;
        $count = count($filtered_blocks);

        if ($pos < 0) {
            $target_index = max(0, $count + $pos + 1);
        } else {
            $target_index = min($pos, $count);
        }

        array_splice($filtered_blocks, $target_index, 0, [$new_block]);

        $updated_content = serialize_blocks($filtered_blocks);

        wp_update_post([
            'ID'           => $post->ID,
            'post_content' => wp_slash($updated_content),
        ]);

        clean_post_cache($post->ID);
        $post->post_content = $updated_content;
    }

    public static function generate_html_list($text): string
    {
        $text = is_array($text) ? $text : explode("\n", (string) $text);
        $html = '<ul>';

        foreach ($text as $item) {
            $clean_item = preg_replace('/^[-*•]\s*/u', '', trim((string) $item));
            if (!empty($clean_item)) {
                $html .= '<li>' . $clean_item . '</li>';
            }
        }
        $html .= '</ul>';

        return $html;
    }

    public static function get_prompt($name, $data): string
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
     * Enregistre la consommation de tokens (entrée / sortie) et calcule le coût estimé en USD ($).
     */
    public static function record_token_usage(int $input_tokens, int $output_tokens, int $total_tokens = 0, string $model_id = ''): void
    {
        if ($total_tokens <= 0) {
            $total_tokens = $input_tokens + $output_tokens;
        }
        if ($total_tokens <= 0) {
            return;
        }

        $prev_total  = (int) get_option('geoopt_total_tokens', 0);
        $prev_input  = (int) get_option('geoopt_input_tokens', 0);
        $prev_output = (int) get_option('geoopt_output_tokens', 0);
        $prev_cost   = (float) get_option('geoopt_estimated_cost_usd', 0.0);

        $rates     = self::get_model_pricing_usd_per_million($model_id ?: (string) GEOOPT::get_option('model', ''));
        $call_cost = (($input_tokens / 1_000_000) * $rates['input']) + (($output_tokens / 1_000_000) * $rates['output']);

        update_option('geoopt_total_tokens', $prev_total + $total_tokens, false);
        update_option('geoopt_input_tokens', $prev_input + $input_tokens, false);
        update_option('geoopt_output_tokens', $prev_output + $output_tokens, false);
        update_option('geoopt_estimated_cost_usd', round($prev_cost + $call_cost, 6), false);
    }

    public static function get_model_pricing_usd_per_million(string $model_id): array
    {
        $m = strtolower($model_id);

        if (str_contains($m, 'haiku')) {
            return ['label' => 'Claude Haiku', 'input' => 1.00, 'output' => 5.00];
        }
        if (str_contains($m, 'opus')) {
            return ['label' => 'Claude Opus', 'input' => 15.00, 'output' => 75.00];
        }
        if (str_contains($m, 'nova-lite')) {
            return ['label' => 'Amazon Nova Lite', 'input' => 0.06, 'output' => 0.24];
        }
        if (str_contains($m, 'nova-pro')) {
            return ['label' => 'Amazon Nova Pro', 'input' => 0.80, 'output' => 3.20];
        }

        return ['label' => 'Claude Sonnet', 'input' => 3.00, 'output' => 15.00];
    }

    public static function get_token_usage_stats(): array
    {
        $total_tokens  = (int) get_option('geoopt_total_tokens', 0);
        $input_tokens  = (int) get_option('geoopt_input_tokens', 0);
        $output_tokens = (int) get_option('geoopt_output_tokens', 0);
        $cost_usd      = (float) get_option('geoopt_estimated_cost_usd', 0.0);
        $pricing       = self::get_model_pricing_usd_per_million((string) GEOOPT::get_option('model', ''));

        $untracked = max(0, $total_tokens - ($input_tokens + $output_tokens));
        if ($untracked > 0) {
            $est_in    = (int) round($untracked * 0.85);
            $est_out   = $untracked - $est_in;
            $cost_usd += (($est_in / 1_000_000) * $pricing['input']) + (($est_out / 1_000_000) * $pricing['output']);
        }

        return [
            'total_tokens'       => $total_tokens,
            'input_tokens'       => $input_tokens,
            'output_tokens'      => $output_tokens,
            'estimated_cost_usd' => $cost_usd,
            'model_label'        => $pricing['label'],
        ];
    }

    public static function format_compact_number(int $number): string
    {
        if ($number >= 1_000_000) {
            return number_format($number / 1_000_000, 2, '.', '') . 'M';
        }
        if ($number >= 1_000) {
            return number_format($number / 1_000, 1, '.', '') . 'k';
        }
        return (string) $number;
    }

    /**
     * Retourne le HTML brut rendu par Gutenberg (hors blocs IA selon $include_reviewed_ai_blocks).
     */
    public static function get_rendered_html($post, bool $include_reviewed_ai_blocks = false): string
    {
        $post = get_post($post);
        if (!$post || empty($post->post_content)) {
            return '';
        }

        $summary_block = GEOOPT::get_option('summary_block_name', '');
        $faq_block     = GEOOPT::get_option('faq_block_name', '');
        $ai_blocks     = array_filter([$summary_block, $faq_block]);

        $exclude_ai = true;
        if ($include_reviewed_ai_blocks) {
            $eval       = self::get_geo_evaluation($post->ID);
            $exclude_ai = !empty($eval['needs_review']);
        }

        $prev_post              = $GLOBALS['post'] ?? null;
        $GLOBALS['post']        = $post;
        self::$rendering_export = true;
        setup_postdata($post);

        $filtered_html = '';
        try {
            $blocks = parse_blocks($post->post_content);
            foreach ($blocks as $block) {
                $name = $block['blockName'] ?? '';
                if ($exclude_ai && $name && in_array($name, $ai_blocks, true)) {
                    continue;
                }
                $filtered_html .= render_block($block);
            }
        } finally {
            self::$rendering_export = false;
            if ($prev_post instanceof \WP_Post) {
                $GLOBALS['post'] = $prev_post;
                setup_postdata($prev_post);
            } else {
                wp_reset_postdata();
            }
        }

        return trim($filtered_html);
    }

    /**
     * Source unique de nettoyage : rend les blocs et retourne un Markdown propre.
     * - $include_reviewed_ai_blocks : inclut Résumé/FAQ validés (VectorDB & .md public).
     * - $keep_links : conserve les liens éditoriaux [Texte](URL) uniquement pour le .md public.
     */
    public static function get_clean_markdown($post, bool $include_reviewed_ai_blocks = false, bool $keep_links = false): string
    {
        $post = get_post($post);
        if (!($post instanceof \WP_Post)) {
            return '';
        }

        $html     = self::get_rendered_html($post, $include_reviewed_ai_blocks);
        $markdown = self::to_markdown($html, $keep_links);

        return trim((string) apply_filters('geoopt_clean_markdown', $markdown, $post, $include_reviewed_ai_blocks, $keep_links));
    }

    /**
     * Nettoie le HTML via DOMDocument/XPath, gère les liens selon $keep_links et convertit en Markdown.
     */
    public static function to_markdown(string $html, bool $keep_links = false): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);

        // 0. Préserver le texte alternatif des images typographiques inline (ex: class="text-to-image") avant suppression des <img>
        foreach (iterator_to_array($xpath->query('//img[contains(concat(" ", normalize-space(@class), " "), " text-to-image ") and normalize-space(@alt) != ""]')) as $img) {
            $altText = trim($img->getAttribute('alt'));
            $img->parentNode?->replaceChild($dom->createTextNode($altText), $img);
        }

        // 1. Suppression de tous les nœuds non éditoriaux, médias et contrôles ARIA
        foreach ($xpath->query(self::XPATH_EXCLUDED_NODES) as $node) {
            $node->parentNode?->removeChild($node);
        }

        // 2. Gestion des liens <a> selon la cible (Prompt/VectorDB vs .md public pour agents IA)
        foreach (iterator_to_array($xpath->query('//a')) as $a) {
            $link_text = trim((string) preg_replace('/\s+/u', ' ', $a->textContent));
            if ($link_text === '') {
                $a->parentNode?->removeChild($a);
                continue;
            }

            $href          = trim($a->getAttribute('href'));
            $is_useless    = ($href === '' || str_starts_with($href, '#') || (bool) preg_match('/^(javascript|vbscript|data):/i', $href));
            $is_block_card = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6 | .//div | .//p | .//ul | .//ol | .//table | .//article | .//section', $a)->length > 0;

            if (!$keep_links || $is_useless || $is_block_card) {
                while ($a->firstChild) {
                    $a->parentNode?->insertBefore($a->firstChild, $a);
                }
                $a->parentNode?->removeChild($a);
                continue;
            }

            if (str_starts_with($href, '//')) {
                $a->setAttribute('href', (is_ssl() ? 'https:' : 'http:') . $href);
            } elseif (str_starts_with($href, '/')) {
                $a->setAttribute('href', home_url($href));
            } elseif (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
                $a->setAttribute('href', home_url('/' . ltrim($href, './')));
            }
        }

        // 3. Séparation propre des balises <time>
        foreach ($xpath->query('//time') as $time) {
            $time->parentNode?->insertBefore($dom->createElement('br'), $time->nextSibling);
        }

        if (!class_exists('League\HTMLToMarkdown\HtmlConverter')) {
            require GEOOPT_DIR . '/vendor/autoload.php';
        }

        $converter = new HtmlConverter([
            'suppress_errors' => true,
            'header_style'    => 'atx',
            'strip_tags'      => true,
            'hard_break'      => false,
            'list_item_style' => '-',
        ]);

        $markdown = $converter->convert($dom->saveHTML());
        $markdown = str_replace('<?xml encoding="utf-8" ?>', '', $markdown);
        $markdown = html_entity_decode($markdown, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $markdown = preg_replace('/[\x{00A0}\x{200B}-\x{200D}\x{FEFF}]/u', ' ', $markdown);
        $markdown = preg_replace('/[ \t]{2,}/', ' ', $markdown);
        $markdown = preg_replace('/^[ \t]+|[ \t]+$/m', '', $markdown);
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown);

        return trim($markdown);
    }

    /**
     * Génère le fichier .txt plat pour la Vector DB directement à partir du Markdown nettoyé (sans liens).
     */
    public static function build_kb_flat_txt(\WP_Post $post): array
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $raw_excerpt = trim((string) $post->post_excerpt);
        $excerpt     = '';
        if ($raw_excerpt !== '') {
            $excerpt = html_entity_decode(wp_strip_all_tags($raw_excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $excerpt = trim((string) preg_replace('/\s+/u', ' ', $excerpt));
        }

        $markdown = self::get_clean_markdown($post, true, false);

        $flat_body = '';
        if ($markdown !== '') {
            $text = preg_replace('/^[-*+]\s+(.+)$/m', "$1\n", $markdown);
            $text = preg_replace('/^#{1,6}\s+/m', '', $text);
            $text = preg_replace('/^>\s?/m', '', $text);
            $text = preg_replace('/(\*\*|__)(.*?)\1/s', '$2', $text);
            $text = preg_replace('/(?<!\w)(\*|_)(?!\s)(.+?)(?<!\s)\1(?!\w)/s', '$2', $text);
            $text = preg_replace('/\\\\([*_#\-`~>\[\]()!])/', '$1', $text);
            $text = str_replace('`', '', $text);

            $blocks   = preg_split("/\n{2,}/", $text) ?: [];
            $segments = [];

            foreach ($blocks as $block) {
                $block = trim((string) preg_replace('/\s+/u', ' ', $block));
                if ($block === '') {
                    continue;
                }

                if (!preg_match('/[.,!?:;…\-–—][”"»\')\]]*$/u', $block)) {
                    $block .= '.';
                }

                $segments[] = $block;
            }

            $flat_body = implode(' ', $segments);
        }

        if ($flat_body === '' && $excerpt === '') {
            return ['title' => $title, 'txt' => ''];
        }

        $lines = [$title, ''];
        if ($excerpt !== '') {
            $lines[] = 'Excerpt: ' . $excerpt;
        }
        if ($flat_body !== '') {
            $lines[] = $flat_body;
        }

        return [
            'title' => $title,
            'txt'   => implode("\n", $lines),
        ];
    }

    public static function get_clean_content($post): string
    {
        return self::get_clean_markdown($post);
    }

    public static function generate_hash($post): string
    {
        return md5(self::get_clean_content($post));
    }

    public static function get_hash($post): string
    {
        return (string) get_post_meta($post->ID, '_geoopt_hash', true);
    }

    public static function update_hash($post): void
    {
        update_post_meta($post->ID, '_geoopt_hash', self::generate_hash($post));
    }

    public static function update_seo($post, $data): void
    {
        if (isset($data['seo_title'])) {
            update_post_meta($post->ID, '_yoast_wpseo_title', sanitize_text_field($data['seo_title']));
        }
        if (isset($data['seo_description'])) {
            update_post_meta($post->ID, '_yoast_wpseo_metadesc', sanitize_textarea_field($data['seo_description']));
        }
    }

    public static function insert_blocks($post, $data, $overwrite = false): void
    {
        $options = GEOOPT::get_option();
        $eval    = self::get_geo_evaluation($post->ID);

        $summary_pos = isset($options['summary_block_position']) ? (int) $options['summary_block_position'] : 1;
        $faq_pos     = isset($options['faq_block_position']) ? (int) $options['faq_block_position'] : -1;

        if (($overwrite || !$eval['has_summary']) && !empty($data['summary'])) {
            $summary = [
                ($options['acf_summary_field'] ?? '') => self::generate_html_list($data['summary']),
            ];
            self::insert_block($post, $options['summary_block_name'] ?? '', $summary, $summary_pos);
        }

        if (($overwrite || !$eval['has_faq']) && !empty($data['faq'])) {
            $repeater_name = $options['acf_faq_repeater_field'] ?? '';
            $q_field_name  = $options['acf_faq_q_field'] ?? '';
            $a_field_name  = $options['acf_faq_a_field'] ?? '';

            $faq = [
                $repeater_name => count($data['faq']),
            ];

            foreach ($data['faq'] as $index => $item) {
                $q_val = sanitize_text_field($item['question'] ?? '');
                $a_val = wp_kses_post(trim($item['answer'] ?? ''));

                $faq["{$repeater_name}_{$index}_{$q_field_name}"] = $q_val;
                $faq["{$repeater_name}_{$index}_{$a_field_name}"] = $a_val;
            }

            self::insert_block($post, $options['faq_block_name'] ?? '', $faq, $faq_pos);
        }
    }

    public static function build_s3_label(string $title): string
    {
        $decoded = html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $ascii   = remove_accents($decoded);
        $lower   = strtolower($ascii);
        $slug    = preg_replace('/[^a-z0-9]+/', '-', $lower);
        $slug    = trim((string) $slug, '-');
        $slug    = substr($slug, 0, 60);
        $slug    = rtrim($slug, '-');

        return $slug !== '' ? $slug : 'page';
    }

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

    public static function normalize_prod_url(string $url): string
    {
        $prod_host = trim((string) GEOOPT::get_option('prod_host', ''));
        if ($prod_host !== '') {
            $current_host = wp_parse_url(home_url(), PHP_URL_HOST);
            if ($current_host && $current_host !== $prod_host) {
                $prod_host = preg_replace('#^https?://#', '', rtrim($prod_host, '/'));
                $url       = str_replace($current_host, $prod_host, $url);
            }
        }
        return $url;
    }
}
