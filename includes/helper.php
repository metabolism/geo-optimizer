<?php

if (!defined('ABSPATH')) exit;

use League\HTMLToMarkdown\HtmlConverter;

class GEOOPT_Helper{

    /**
     * Chiffre une chaîne en AES-256-CBC via les sels natifs WordPress.
     */
    public static function encrypt_secret($plaintext) {

        if (empty($plaintext))
            return '';

        $key = hash('sha256', LOGGED_IN_KEY . LOGGED_IN_SALT, true);
        $iv_length = openssl_cipher_iv_length('aes-256-cbc');
        $iv = openssl_random_pseudo_bytes($iv_length);

        $encrypted = openssl_encrypt($plaintext, 'aes-256-cbc', $key, 0, $iv);
        if ($encrypted === false)
            return '';

        // On concatène le vecteur d'initialisation (IV) avec le texte chiffré
        return base64_encode($iv . '::' . $encrypted);
    }

    /**
     * Déchiffre une chaîne chiffrée avec geo_opt_encrypt_secret.
     */
    public static function decrypt_secret($cipher_data) {

        if (empty($cipher_data))
            return '';

        $decoded = base64_decode($cipher_data, true);

        if ($decoded === false || strpos($decoded, '::') === false)
            return '';

        list($iv, $encrypted) = explode('::', $decoded, 2);
        $key = hash('sha256', LOGGED_IN_KEY . LOGGED_IN_SALT, true);

        return openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
    }

    /**
     * @param $post_id
     * @return array
     */
    public static function get_geo_evaluation($post_id){

        $eval = maybe_unserialize(get_post_meta($post_id, 'geoopt_eval', true));

        if( !is_array( $eval ) )
            $eval = [];

        $eval = array_merge([
            'has_summary'=>false,
            'has_faq'=>false,
            'is_outdated'=>false,
            'last_generated'=>false,
            'needs_review'=>false,
            'has_discrepancy'=>false,
            'discrepancy_txt'=>'',
            'has_seo_title'=>false,
            'has_seo_metadesc'=>false,
            'include_in_llmstxt'=>false,
            'model'=>'',
            'provider'=>''
        ], $eval);

        $eval['score'] = self::get_geo_score($eval);

        return $eval;
    }

    /**
     * @param $post_id
     * @param $data
     * @return array
     */
    public static function set_geo_evaluation($post_id, $data){

        $eval = self::get_geo_evaluation($post_id);
        $eval = array_merge($eval, $data);

        update_post_meta($post_id, 'geoopt_eval', $eval);

        return $eval;
    }

    public static function get_geo_score($eval)
    {
        $score = 0;
        $point = 100/7;

        if( $eval['has_summary'] )
            $score += $point;

        if( $eval['has_faq'] )
            $score += $point;

        if( !$eval['has_discrepancy'] )
            $score += $point;

        if( !$eval['is_outdated'] )
            $score += $point;

        if( !$eval['needs_review'] )
            $score += $point;

        if( $eval['has_seo_title'] )
            $score += $point;

        if( $eval['has_seo_metadesc'] )
            $score += $point;

        return $score;
    }

    /**
     * @param $eval
     * @return array
     */
    public static function get_issues($eval){

        $issues = [];

        if( !$eval['has_summary'] )
            $issues[] = 'bloc résumé manquant';

        if( !$eval['has_faq'] )
            $issues[] = 'bloc FAQ manquant';

        if( $eval['has_discrepancy'] )
            $issues[] = 'divergences détectées';

        if( $eval['is_outdated'] )
            $issues[] = "n'est plus à jour";

        if( $eval['needs_review'] )
            $issues[] = "a besoin de relecture";

        if( !$eval['has_seo_title'] )
            $issues[] = "n'a pas de titre SEO";

        if( !$eval['has_seo_metadesc'] )
            $issues[] = "n'a pas de description SEO";

        return $issues;
    }

    /**
     * @param $score
     * @return string
     */
    public static function get_color_code($score){

        if( !$score )
            return 'grey';

        $color_code = 'red';

        if( $score > 50 )
            $color_code = 'orange';

        if( $score == 100 )
            $color_code = 'green';

        return $color_code;
    }

    private static function geo_opt_get_block_field_key($block_name, $field_name, $subfield_name = null) {

        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields'))
            return null;

        // 1. Récupérer tous les groupes de champs associés à ce bloc
        $groups = acf_get_field_groups([
            'block' => $block_name
        ]);

        if (empty($groups))
            return null;

        foreach ($groups as $group) {

            $fields = acf_get_fields($group['key']);

            if (empty($fields))
                continue;

            foreach ($fields as $field) {
                if ($field['name'] === $field_name) {
                    // Cas 1 : On cherche un sous-champ à l'intérieur d'un répéteur ou groupe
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

    /**
     * @param $post
     * @param $block_name
     * @param $block_data
     * @param $position
     * @return void
     */
    private static function insert_block(&$post, $block_name, $block_data, $position = 1)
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
                'mode'      => 'preview'
            ],
            'innerBlocks'  => [],
            'innerHTML'    => '',
            'innerContent' => [],
        ];

        // Relire le post_content brut directement depuis la BDD (sans cache objet)
        global $wpdb;
        $fresh_content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post->ID));
        if ($fresh_content === '') {
            $fresh_content = $post->post_content;
        }

        $existing_blocks = parse_blocks($fresh_content);

        // Ne retirer QUE l'éventuelle ancienne occurrence de CE même bloc et les sauts de ligne vides entre blocs
        $filtered_blocks = array_values(array_filter($existing_blocks, function ($block) use ($block_name) {
            if (empty($block['blockName']) && trim($block['innerHTML'] ?? '') === '') {
                return false;
            }
            return ($block['blockName'] ?? '') !== $block_name;
        }));

        $pos   = (int) $position;
        $count = count($filtered_blocks);

        // Support des positions négatives (-1 = tout à la fin après le dernier bloc)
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

    /**
     * @param $text
     * @return string
     */
    public static function generate_html_list($text){

        $text = is_array($text) ? $text : explode("\n", $text);

        $html = '<ul>';

        foreach ($text as $item) {

            $clean_item = preg_replace('/^[-*•]\s*/u', '', trim($item));

            if (!empty($clean_item))
                $html .= '<li>' . $clean_item . '</li>';
        }
        $html .= '</ul>';

        return $html;
    }

    /**
     * @param $name
     * @param $data
     * @return false|string|string[]
     */
    public static function get_prompt($name, $data)
    {
        if( !is_file(GEOOPT_DIR.'/prompt/'.$name.'.txt') )
            return '';

        $prompt = file_get_contents(GEOOPT_DIR.'/prompt/'.$name.'.txt');

        foreach($data as $key=>$value)
            $prompt = str_replace('{'.$key.'}', $value, $prompt);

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

        $rates = self::get_model_pricing_usd_per_million($model_id ?: (string) GEOOPT::get_option('model', ''));
        $call_cost = (($input_tokens / 1_000_000) * $rates['input']) + (($output_tokens / 1_000_000) * $rates['output']);

        update_option('geoopt_total_tokens', $prev_total + $total_tokens, false);
        update_option('geoopt_input_tokens', $prev_input + $input_tokens, false);
        update_option('geoopt_output_tokens', $prev_output + $output_tokens, false);
        update_option('geoopt_estimated_cost_usd', round($prev_cost + $call_cost, 6), false);
    }

    /**
     * Retourne les tarifs publics USD / 1M tokens selon le modèle configuré.
     */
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

        // Défaut : Claude Sonnet (3.5 / 3.7 / 4.x) — $3 / 1M input, $15 / 1M output
        return ['label' => 'Claude Sonnet', 'input' => 3.00, 'output' => 15.00];
    }

    /**
     * Retourne les statistiques consolidées de consommation tokens & budget ($).
     */
    public static function get_token_usage_stats(): array
    {
        $total_tokens  = (int) get_option('geoopt_total_tokens', 0);
        $input_tokens  = (int) get_option('geoopt_input_tokens', 0);
        $output_tokens = (int) get_option('geoopt_output_tokens', 0);
        $cost_usd      = (float) get_option('geoopt_estimated_cost_usd', 0.0);
        $pricing       = self::get_model_pricing_usd_per_million((string) GEOOPT::get_option('model', ''));

        // Si des tokens historiques existent avant la ventilation entrée/sortie, on les intègre au coût
        $untracked = max(0, $total_tokens - ($input_tokens + $output_tokens));
        if ($untracked > 0) {
            $est_in   = (int) round($untracked * 0.85);
            $est_out  = $untracked - $est_in;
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

    /**
     * Formate un nombre en écriture compacte lisible dans la toolbar (ex: 12 450 -> 12.5k, 1 250 000 -> 1.25M).
     */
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
     * Génère le Markdown structuré et nettoyé d'un post pour l'envoi aux LLMs (Prompt principal, résumé, RAG).
     * Exclut les blocs résumé/FAQ générés par le plugin ainsi que les éléments décoratifs/masqués.
     */
    public static function get_clean_markdown($post): string
    {
        $post = get_post($post);

        if (!$post || empty($post->post_content)) {
            return '';
        }

        $summary_block   = GEOOPT::get_option('summary_block_name');
        $faq_block       = GEOOPT::get_option('faq_block_name');
        $excluded_blocks = array_filter([$summary_block, $faq_block]);

        $prev_post = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        $blocks = parse_blocks($post->post_content);
        $filtered_html = '';

        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            if ($name && in_array($name, $excluded_blocks, true)) {
                continue;
            }
            $filtered_html .= render_block($block);
        }

        if ($prev_post instanceof \WP_Post) {
            $GLOBALS['post'] = $prev_post;
            setup_postdata($prev_post);
        } else {
            wp_reset_postdata();
        }

        return self::to_markdown($filtered_html);
    }

    public static function get_clean_content($post) {
        return self::get_clean_markdown($post);
    }

    /**
     * @param $post
     * @return string
     */
    public static function generate_hash($post){

        $target_text = self::get_clean_content($post);
        return md5($target_text);
    }

    /**
     * @param $post
     * @return string
     */
    public static function get_hash($post){

        return get_post_meta($post->ID, '_geoopt_hash', true);
    }

    /**
     * @param $post
     * @return void
     */
    public static function update_hash($post){

        $hash = self::generate_hash($post);
        update_post_meta($post->ID, '_geoopt_hash', $hash);
    }

    /**
     * @param $post
     * @param $data
     * @return void
     */
    public static function update_seo($post, $data){

        update_post_meta($post->ID, '_yoast_wpseo_title', sanitize_text_field($data['seo_title']));
        update_post_meta($post->ID, '_yoast_wpseo_metadesc', sanitize_textarea_field($data['seo_description']));
    }

    /**
     * @param $post
     * @param $data
     * @param bool $overwrite
     * @return void
     */
    public static function insert_blocks($post, $data, $overwrite = false){

        $options = GEOOPT::get_option();
        $eval = self::get_geo_evaluation($post->ID);

        $summary_pos = isset($options['summary_block_position']) ? (int) $options['summary_block_position'] : 1;
        $faq_pos     = isset($options['faq_block_position']) ? (int) $options['faq_block_position'] : -1;

        if( ($overwrite || !$eval['has_summary']) && !empty($data['summary']) ){

            $summary[$options['acf_summary_field']??''] = GEOOPT_Helper::generate_html_list($data['summary']);
            self::insert_block($post, $options['summary_block_name']??'', $summary, $summary_pos);
        }

        if( ($overwrite || !$eval['has_faq']) && !empty($data['faq']) ){

            $repeater_name = $options['acf_faq_repeater_field']??'';
            $q_field_name = $options['acf_faq_q_field']??'';
            $a_field_name = $options['acf_faq_a_field']??'';

            $faq = [
                $repeater_name => count($data['faq']),
            ];

            foreach ($data['faq'] as $index => $item) {

                $q_val = sanitize_text_field($item['question'] ?? '');
                $a_val = wp_kses_post(trim($item['answer'] ?? ''));

                $faq["{$repeater_name}_{$index}_{$q_field_name}"]  = $q_val;
                $faq["{$repeater_name}_{$index}_{$a_field_name}"]  = $a_val;
            }

            self::insert_block($post, $options['faq_block_name']??'', $faq, $faq_pos);
        }
    }

    public static function to_markdown(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        // 1. Chargement dans DOMDocument (natif PHP, encodage UTF-8 forcé)
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);

        // 2. Supprimer les balises non éditoriales et les éléments masqués (accessibilité / modals / formulaires)
        $nodesToRemove = $xpath->query(
            '//script | //style | //svg | //form | //dialog | //nav | //picture | //iframe | //object | //embed | ' .
            '//*[@aria-hidden="true"] | //*[@hidden] | //*[@inert] | //*[@data-llm-ignore]  | //*[@data-nosnippet] | ' .
            '//*[contains(concat(" ", normalize-space(@class), " "), " sr-only ")] | ' .
            '//*[contains(concat(" ", normalize-space(@class), " "), " llm-ignore ")] | ' .
            '//*[contains(concat(" ", normalize-space(@class), " "), " no-index ")] | ' .
            '//*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")]'
        );
        foreach ($nodesToRemove as $node) {
            $node->parentNode?->removeChild($node);
        }

        // 3. Remplacer les <a href="#..."> (ancres locales de modales/menus) ou <a> sans href par leur texte brut
        foreach (iterator_to_array($xpath->query('//a[not(@href) or starts-with(@href, "#")]')) as $a) {
            $textNode = $dom->createTextNode($a->textContent);
            $a->parentNode?->replaceChild($textNode, $a);
        }

        // 4. S'assurer que les balises <time> ne se collent pas au texte suivant lors du strip_tags
        foreach ($xpath->query('//time') as $time) {
            $time->parentNode?->insertBefore($dom->createElement('br'), $time->nextSibling);
        }

        // 5. Gérer génériquement les cartes englobées dans un <a> et supprimer les liens vides (ex: ex-images)
        foreach (iterator_to_array($xpath->query('//a[@href]')) as $a) {
            if (trim($a->textContent) === '') {
                $a->parentNode?->removeChild($a);
                continue;
            }

            // Si le lien englobe un titre (h1 à h6), on ne lie que le titre et on déplie le reste du contenu
            $headings = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $a);
            if ($headings->length > 0) {
                /** @var \DOMElement $heading */
                $heading = $headings->item(0);
                $newLink = $dom->createElement('a', htmlspecialchars(trim($heading->textContent)));
                $newLink->setAttribute('href', $a->getAttribute('href'));

                while ($heading->firstChild) {
                    $heading->removeChild($heading->firstChild);
                }
                $heading->appendChild($newLink);

                while ($a->firstChild) {
                    $a->parentNode?->insertBefore($a->firstChild, $a);
                }
                $a->parentNode?->removeChild($a);
            }
        }

        if( !class_exists('League\HTMLToMarkdown\HtmlConverter') )
            require GEOOPT_DIR . '/vendor/autoload.php';

        // 6. Conversion HTML -> Markdown
        $converter = new HtmlConverter([
            'suppress_errors' => false,
            'header_style'    => 'atx',
            'strip_tags'      => true,
            'hard_break'      => false,
            'list_item_style' => '-',
        ]);

        $markdown = $converter->convert($dom->saveHTML());

        // 7. Nettoyage typographique générique
        $markdown = preg_replace('/\[\s*([^\]]+?)\s*\]\(/', '[$1](', $markdown); // Supprime les espaces dans [ texte ](url)
        $markdown = preg_replace('/[ \t]{2,}/', ' ', $markdown);                 // Réduit les espaces multiples sur une ligne
        $markdown = preg_replace('/^[ \t]+|[ \t]+$/m', '', $markdown);           // Supprime l'indentation résiduelle
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown);                 // Max 1 ligne vide entre blocs
        $markdown = html_entity_decode($markdown, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return str_replace('<?xml encoding="utf-8" ?>', '', trim($markdown));
    }

    /**
     * Génère le <libellé> S3 dérivé du titre selon la spec DSI :
     * sans accents, minuscules, tout non-alphanumérique remplacé par "-", coupé à 60 caractères.
     */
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

    /**
     * Récupère le code langue ISO 639-1 en minuscules (WPML -> Polylang -> postmeta -> locale WP)
     */
    public static function get_post_language(int $post_id = 0): string
    {
        $lang = '';

        // 1. WPML
        if ($post_id > 0 && has_filter('wpml_post_language_details')) {
            $details = apply_filters('wpml_post_language_details', null, $post_id);
            if (is_array($details) && !empty($details['language_code'])) {
                $lang = $details['language_code'];
            }
        }

        // 2. Polylang
        if ($lang === '' && $post_id > 0 && function_exists('pll_get_post_language')) {
            $pll = pll_get_post_language($post_id, 'slug');
            if (!empty($pll)) {
                $lang = $pll;
            }
        }

        // 3. Fallback locale WordPress
        if ($lang === '') {
            $locale = get_locale();
            $lang   = explode('_', str_replace('-', '_', $locale))[0] ?? 'fr';
        }

        return strtolower(substr(trim($lang), 0, 2)) ?: 'fr';
    }

    /**
     * Permet de forcer optionnellement le domaine de prod sur un env de dev/staging
     * (pour que le filtre url != page_courante et les métadonnées S3 restent cohérents)
     */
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

    /**
     * Construit le contenu exact du fichier .txt attendu par la Knowledge Base S3 :
     * <titre>
     * <ligne vide>
     * Excerpt: <extrait si la page en a un>
     * <texte de la page, à plat sur une ligne, sans HTML ni entités>
     */
    public static function build_kb_flat_txt(\WP_Post $post): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        // Excerpt : uniquement si la page possède explicitement un extrait (post_excerpt)
        $raw_excerpt = trim((string) $post->post_excerpt);
        $excerpt     = '';
        if ($raw_excerpt !== '') {
            $excerpt = html_entity_decode(wp_strip_all_tags($raw_excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $excerpt = trim(preg_replace('/\s+/u', ' ', $excerpt));
        }

        // Rendu des blocs éditoriaux (en excluant les blocs IA non validés)
        $eval          = self::get_geo_evaluation($post->ID);
        $needs_review  = !empty($eval['needs_review']);
        $summary_block = GEOOPT::get_option('summary_block_name', '');
        $faq_block     = GEOOPT::get_option('faq_block_name', '');

        $prev_post = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        $blocks = parse_blocks($post->post_content);
        $html   = '';
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            if ($needs_review && $name && in_array($name, [$summary_block, $faq_block], true)) {
                continue;
            }
            $html .= render_block($block);
        }

        if ($prev_post instanceof \WP_Post) {
            $GLOBALS['post'] = $prev_post;
            setup_postdata($prev_post);
        } else {
            wp_reset_postdata();
        }

        // Nettoyage DOM préalable pour retirer <script>, <style>, <svg>, <nav>, data-llm-ignore, sr-only...
        $flat_body = '';
        if (trim($html) !== '') {
            $dom = new \DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();

            $xpath = new \DOMXPath($dom);
            $nodes = $xpath->query(
                '//script | //style | //svg | //form | //dialog | //nav | //picture | //iframe | //noscript | ' .
                '//*[@aria-hidden="true"] | //*[@hidden] | //*[@inert] | //*[@data-llm-ignore] | //*[@data-nosnippet] | ' .
                '//*[contains(concat(" ", normalize-space(@class), " "), " sr-only ")] | ' .
                '//*[contains(concat(" ", normalize-space(@class), " "), " llm-ignore ")] | ' .
                '//*[contains(concat(" ", normalize-space(@class), " "), " no-index ")] | ' .
                '//*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")]'
            );
            foreach ($nodes as $node) {
                $node->parentNode?->removeChild($node);
            }

            // Insérer un espace avant la fermeture des blocs pour éviter que deux mots se collent lors de la mise à plat
            foreach ($xpath->query('//p | //div | //li | //h1 | //h2 | //h3 | //h4 | //h5 | //h6 | //br | //tr | //td | //th | //section | //article | //time') as $el) {
                $el->appendChild($dom->createTextNode(' '));
            }

            $clean_html = $dom->saveHTML();
            // Double décodage pour éliminer même les entités doublement encodées (&amp;rsquo; -> ’)
            $text = wp_strip_all_tags($clean_html);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = wp_strip_all_tags($text); // Sécurité si une balise était encodée en &lt;div&gt;

            // Nettoyage des espaces insécables / caractères invisibles et mise à plat stricte sur UNE seule ligne
            $text      = preg_replace('/[\x{00A0}\x{200B}-\x{200D}\x{FEFF}]/u', ' ', $text);
            $flat_body = trim(preg_replace('/\s+/u', ' ', $text));
        }

        if ($flat_body === '' && $excerpt === '') {
            return ['title' => $title, 'txt' => ''];
        }

        $lines   = [];
        $lines[] = $title;
        $lines[] = '';
        if ($excerpt !== '') {
            $lines[] = 'Excerpt: ' . $excerpt;
        }
        $lines[] = $flat_body;

        return [
            'title' => $title,
            'txt'   => implode("\n", $lines),
        ];
    }
}
