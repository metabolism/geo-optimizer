<?php

namespace GeoOptimizer;

use GeoOptimizer\Provider\ProviderInterface;
use GeoOptimizer\Service\ContentExtractor;
use GeoOptimizer\Service\Evaluation;
use GeoOptimizer\Service\VectorIndexer;

if (!defined('ABSPATH')) {
    exit;
}

class Generation
{
    public const TIMING_OPTION = 'geoopt_generation_timing';
    public const DEFAULT_DURATION_SECONDS = 15.0;

    private ProviderInterface $provider;

    public function __construct()
    {
        add_action('wp_ajax_geo_opt_check_connection', [$this, 'check_connection_handler']);
        add_action('geo_opt_generate', [$this, 'generate_content'], 10, 2);
        add_action('wp_ajax_geo_opt_generate', [$this, 'ajax_generate_handler']);

        $this->provider = Plugin::get_provider();
    }

    public function ajax_generate_handler(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        $post_id = intval($_POST['post_id'] ?? 0);
        $post    = get_post($post_id);

        if (!$post) {
            wp_send_json_error(['message' => 'Post introuvable.'], 404);
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'Autorisation refusée.'], 403);
        }

        $custom_instruction = sanitize_textarea_field(wp_unslash($_POST['custom_instruction'] ?? ''));
        $update_seo_meta    = filter_var($_POST['update_seo_meta'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $rewrite_blocs      = filter_var($_POST['rewrite_blocs'] ?? false, FILTER_VALIDATE_BOOLEAN);

        try {
            $geo_evaluation = $this->generate_content($post, [
                'custom_instruction' => $custom_instruction,
                'update_seo_meta'    => $update_seo_meta,
                'rewrite_blocs'      => $rewrite_blocs,
            ]);

            wp_send_json_success(['evaluation' => $geo_evaluation]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * @param \WP_Post $post
     * @param array $attrs
     * @return array
     * @throws \Exception
     */
    public function generate_content($post, $attrs = []): array
    {
        $started_at = microtime(true);
        $post       = get_post($post);
        if (!($post instanceof \WP_Post)) {
            throw new \Exception('Article/Page introuvable.');
        }

        $permalink = (string) get_permalink($post);
        $title     = html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $brand     = html_entity_decode(get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 1. Markdown propre de la page courante (sans liens ni médias pour économiser les tokens)
        $target_markdown = ContentExtractor::get_clean_markdown($post, false, false);

        if (empty($target_markdown)) {
            throw new \Exception('Le contenu de la page est vide. Impossible de générer une analyse.');
        }

        // 2. Génération d'un résumé dense pour interroger la Vector DB
        $summary_prompt = Helper::get_prompt('summary', [
            'title'    => $title,
            'raw_text' => mb_substr($target_markdown, 0, 15000),
        ]);

        $target_summary = (string) $this->provider->converse($summary_prompt, ['maxTokens' => 400, 'temperature' => 0.0]);

        if (empty($target_summary)) {
            throw new \Exception('Le modèle ne peut pas générer de résumé dense pour le texte fourni.');
        }

        // 3. Recherche sémantique dans la Vector DB -> reconstruction du Markdown propre depuis WordPress via post_id
        $passages         = $this->provider->retrieve($permalink, $target_summary, 3);
        $extended_context = '';

        if (!empty($passages)) {
            $extended_context = "\n=== PAGES PROCHES ===\n\n";
            $cur_blog_id      = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
            $seen_ids         = [$post->ID => true];

            foreach ($passages as $passage) {
                $passage_blog = !empty($passage['blog_id']) ? (int) $passage['blog_id'] : $cur_blog_id;
                $same_blog    = ($passage_blog === $cur_blog_id);
                $related_id   = $same_blog ? (int) ($passage['post_id'] ?? 0) : 0;

                if ($same_blog && $related_id <= 0 && !empty($passage['url'])) {
                    $related_id = url_to_postid($passage['url']);
                }

                if ($related_id > 0) {
                    if (isset($seen_ids[$related_id])) {
                        continue;
                    }
                    $seen_ids[$related_id] = true;
                }

                $related_post = $related_id > 0 ? get_post($related_id) : null;

                if ($related_post && VectorIndexer::is_indexable($related_post)) {
                    $rel_title    = html_entity_decode(wp_strip_all_tags(get_the_title($related_post)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $rel_url      = get_permalink($related_post);
                    $rel_markdown = ContentExtractor::get_clean_markdown($related_post, false, false);

                    if (mb_strlen($rel_markdown) > 25000) {
                        $rel_markdown = mb_substr($rel_markdown, 0, 25000);
                        $last_nl      = mb_strrpos($rel_markdown, "\n");
                        if ($last_nl !== false) {
                            $rel_markdown = mb_substr($rel_markdown, 0, $last_nl);
                        }
                    }

                    if ($rel_markdown !== '') {
                        $extended_context .= "Source: {$rel_title} ({$rel_url})\n\n{$rel_markdown}\n\n---\n\n";
                        continue;
                    }
                }

                if (!empty($passage['text'])) {
                    $extended_context .= "Source: {$passage['title']} ({$passage['url']})\n\n{$passage['text']}\n\n---\n\n";
                }
            }
        }

        $instruction_block = !empty($attrs['custom_instruction'])
            ? "CONSIGNE SPÉCIFIQUE DU RÉDACTEUR :\n" . $attrs['custom_instruction']
            : '';

        $main_prompt = Helper::get_prompt('main', [
            'style'             => Plugin::get_option('style', 'ton clair, professionnel et synthétique'),
            'global_guidelines' => Plugin::get_option('global_guidelines', ''),
            'faq_count'         => Plugin::get_option('faq_count', 4),
            'brand'             => $brand,
            'title'             => $title,
            'url'               => $permalink,
            'instruction_block' => $instruction_block,
            'content'           => $target_markdown,
            'extended_context'  => $extended_context,
        ]);

        $response = $this->provider->converse($main_prompt, ['maxTokens' => 1800, 'temperature' => 0.0], '', true);

        if (!empty(Plugin::get_option('debug_mode'))) {
            update_post_meta($post->ID, '_geoopt_debug_prompts', [
                'captured_at'    => current_time('mysql'),
                'model'          => Plugin::get_option('model', ''),
                'summary_prompt' => $summary_prompt,
                'summary_output' => $target_summary,
                'passages_count' => count($passages ?? []),
                'main_prompt'    => $main_prompt,
            ]);
        }

        if (!is_array($response) || empty($response)) {
            throw new \Exception('Réponse JSON invalide retournée par le modèle.');
        }

        if (!empty($attrs['update_seo_meta'])) {
            self::update_seo($post, $response);
        }

        $prev_eval       = Evaluation::get($post->ID);
        $blocks_modified = self::insert_blocks($post, $response, !empty($attrs['rewrite_blocs']), $prev_eval);
        Evaluation::update_hash($post);

        $seo_title    = get_post_meta($post->ID, '_yoast_wpseo_title', true);
        $seo_metadesc = get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);

        $eval = [
            'has_summary'      => $blocks_modified['summary'] || !empty($prev_eval['has_summary']),
            'has_faq'          => $blocks_modified['faq'] || !empty($prev_eval['has_faq']),
            'last_generated'   => current_time('mysql'),
            'validated_at'     => $blocks_modified['any'] ? '' : (string) ($prev_eval['validated_at'] ?? ''),
            'model'            => Plugin::get_option('model'),
            'provider'         => Plugin::get_option('provider'),
            'needs_review'     => $blocks_modified['any'] ? true : !empty($prev_eval['needs_review']),
            'is_outdated'      => false,
            'choices'          => sanitize_text_field((string) ($response['choices'] ?? '')),
            'has_discrepancy'  => !empty($response['discrepancies'] ?? ''),
            'discrepancy_txt'  => (string) ($response['discrepancies'] ?? ''),
            'has_seo_title'    => !empty($seo_title),
            'has_seo_metadesc' => !empty($seo_metadesc),
        ];

        self::record_duration(microtime(true) - $started_at);

        return Evaluation::set($post->ID, $eval);
    }

    /**
     * Retourne la durée moyenne (en secondes) des 20 dernières générations réussies.
     */
    public static function get_avg_duration(): float
    {
        $durations = get_option(self::TIMING_OPTION, []);
        if (!is_array($durations) || empty($durations)) {
            return self::DEFAULT_DURATION_SECONDS;
        }

        $values = array_filter(array_map('floatval', $durations), static fn (float $v): bool => $v > 0);
        if (empty($values)) {
            return self::DEFAULT_DURATION_SECONDS;
        }

        return round(array_sum($values) / count($values), 1);
    }

    /**
     * Enregistre la durée d'exécution d'une génération dans une fenêtre glissante de 20 appels.
     */
    public static function record_duration(float $seconds): void
    {
        $durations   = get_option(self::TIMING_OPTION, []);
        $durations   = is_array($durations) ? array_values(array_map('floatval', $durations)) : [];
        $durations[] = max(0.5, round($seconds, 2));

        if (count($durations) > 20) {
            $durations = array_slice($durations, -20);
        }

        update_option(self::TIMING_OPTION, $durations, false);
    }

    public function check_connection_handler(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        try {
            $this->provider->check_connection_handler();

            update_option('geoopt_enabled', true);
            wp_send_json_success([
                'message'  => 'Connexion et modèle validés avec succès.',
                'provider' => $this->provider->get_name(),
            ]);
        } catch (\Throwable $t) {
            update_option('geoopt_enabled', false);
            wp_send_json_error(['message' => $t->getMessage()]);
        }
    }

    private static function update_seo(\WP_Post $post, array $data): void
    {
        if (isset($data['seo_title'])) {
            update_post_meta($post->ID, '_yoast_wpseo_title', sanitize_text_field($data['seo_title']));
        }
        if (isset($data['seo_description'])) {
            update_post_meta($post->ID, '_yoast_wpseo_metadesc', sanitize_textarea_field($data['seo_description']));
        }
    }

    /**
     * Insère ou remplace les blocs Résumé/FAQ si demandé et retourne le détail des blocs modifiés.
     *
     * @return array{summary: bool, faq: bool, any: bool}
     */
    private static function insert_blocks(\WP_Post $post, array $data, bool $overwrite = false, ?array $eval = null): array
    {
        $options = Plugin::get_option();
        $eval    = $eval ?? Evaluation::get($post->ID);

        $summary_block = (string) ($options['summary_block_name'] ?? '');
        $faq_block     = (string) ($options['faq_block_name'] ?? '');
        $summary_pos   = isset($options['summary_block_position']) ? (int) $options['summary_block_position'] : 1;
        $faq_pos       = isset($options['faq_block_position']) ? (int) $options['faq_block_position'] : -1;

        $insert_summary = ($overwrite || empty($eval['has_summary'])) && !empty($data['summary']) && $summary_block !== '';
        $insert_faq     = ($overwrite || empty($eval['has_faq'])) && !empty($data['faq']) && $faq_block !== '';

        if (!$insert_summary && !$insert_faq) {
            return ['summary' => false, 'faq' => false, 'any' => false];
        }

        // Poser le verrou de relecture avant wp_update_post() pour éviter toute synchro S3 prématurée via save_post.
        Evaluation::set($post->ID, [
            'needs_review' => true,
            'validated_at' => '',
        ]);

        if ($insert_summary) {
            $summary = [
                ($options['acf_summary_field'] ?? '') => self::generate_html_list($data['summary']),
            ];
            self::insert_block($post, $summary_block, $summary, $summary_pos);
        }

        if ($insert_faq) {
            $repeater_name = (string) ($options['acf_faq_repeater_field'] ?? '');
            $q_field_name  = (string) ($options['acf_faq_q_field'] ?? '');
            $a_field_name  = (string) ($options['acf_faq_a_field'] ?? '');

            $faq = [
                $repeater_name => count($data['faq']),
            ];

            foreach ($data['faq'] as $index => $item) {
                $q_val = sanitize_text_field($item['question'] ?? '');
                $a_val = wp_kses_post(trim($item['answer'] ?? ''));

                $faq["{$repeater_name}_{$index}_{$q_field_name}"] = $q_val;
                $faq["{$repeater_name}_{$index}_{$a_field_name}"] = $a_val;
            }

            self::insert_block($post, $faq_block, $faq, $faq_pos);
        }

        return [
            'summary' => $insert_summary,
            'faq'     => $insert_faq,
            'any'     => true,
        ];
    }

    private static function insert_block(\WP_Post &$post, string $block_name, array $block_data, int $position = 1): void
    {
        if ($block_name === '') {
            return;
        }

        foreach ($block_data as $name => $value) {
            if (str_starts_with((string) $name, '_')) {
                continue;
            }
            $key = self::get_acf_block_field_key($block_name, (string) $name);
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

        $filtered_blocks = array_values(array_filter($existing_blocks, static function ($block) use ($block_name) {
            if (empty($block['blockName']) && trim($block['innerHTML'] ?? '') === '') {
                return false;
            }
            return ($block['blockName'] ?? '') !== $block_name;
        }));

        $count        = count($filtered_blocks);
        $target_index = $position < 0
            ? max(0, $count + $position + 1)
            : min($position, $count);

        array_splice($filtered_blocks, $target_index, 0, [$new_block]);

        $updated_content = serialize_blocks($filtered_blocks);

        wp_update_post([
            'ID'           => $post->ID,
            'post_content' => wp_slash($updated_content),
        ]);

        clean_post_cache($post->ID);
        $post->post_content = $updated_content;
    }

    private static function get_acf_block_field_key(string $block_name, string $field_name, ?string $subfield_name = null): ?string
    {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return null;
        }

        $groups = acf_get_field_groups(['block' => $block_name]);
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

    private static function generate_html_list($text): string
    {
        $items = is_array($text) ? $text : explode("\n", (string) $text);
        $html  = '<ul>';

        foreach ($items as $item) {
            $clean_item = preg_replace('/^[-*•]\s*/u', '', trim((string) $item));
            if (!empty($clean_item)) {
                $html .= '<li>' . $clean_item . '</li>';
            }
        }
        $html .= '</ul>';

        return $html;
    }
}
