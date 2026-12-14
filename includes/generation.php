<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Generation
{
    private GEOOPT_Provider $provider;

    public function __construct()
    {
        add_action('wp_ajax_geo_opt_check_connection', [$this, 'check_connection_handler']);
        add_action('geo_opt_generate', [$this, 'generate_content'], 10, 2);
        add_action('wp_ajax_geo_opt_generate', [$this, 'ajax_generate_handler']);

        $this->provider = GEOOPT::get_provider();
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
        $post = get_post($post);
        if (!($post instanceof \WP_Post)) {
            throw new \Exception('Article/Page introuvable.');
        }

        $permalink = (string) get_permalink($post);
        $title     = html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $brand     = html_entity_decode(get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 1. Markdown propre de la page courante (sans liens ni médias pour économiser les tokens)
        $target_markdown = GEOOPT_Helper::get_clean_markdown($post, false, false);

        if (empty($target_markdown)) {
            throw new \Exception('Le contenu de la page est vide. Impossible de générer une analyse.');
        }

        // 2. Génération d'un résumé dense pour interroger la Vector DB
        $summary_prompt = GEOOPT_Helper::get_prompt('summary', [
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
            $seen_ids         = [$post->ID => true];

            foreach ($passages as $passage) {
                $related_id = (int) ($passage['post_id'] ?? 0);
                if ($related_id <= 0 && !empty($passage['url'])) {
                    $related_id = url_to_postid($passage['url']);
                }

                if ($related_id > 0) {
                    if (isset($seen_ids[$related_id])) {
                        continue;
                    }
                    $seen_ids[$related_id] = true;
                }

                $related_post = $related_id > 0 ? get_post($related_id) : null;

                if ($related_post && GEOOPT_Vector_Indexer::is_indexable($related_post)) {
                    $rel_title    = html_entity_decode(wp_strip_all_tags(get_the_title($related_post)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $rel_url      = get_permalink($related_post);
                    $rel_markdown = GEOOPT_Helper::get_clean_markdown($related_post, false, false);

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

        $main_prompt = GEOOPT_Helper::get_prompt('main', [
            'style'             => GEOOPT::get_option('style', 'ton clair, professionnel et synthétique'),
            'global_guidelines' => GEOOPT::get_option('global_guidelines', ''),
            'faq_count'         => GEOOPT::get_option('faq_count', 4),
            'brand'             => $brand,
            'title'             => $title,
            'url'               => $permalink,
            'instruction_block' => $instruction_block,
            'content'           => $target_markdown,
            'extended_context'  => $extended_context,
        ]);

        $response = $this->provider->converse($main_prompt, ['maxTokens' => 1800, 'temperature' => 0.0], '', true);

        if (!empty(GEOOPT::get_option('debug_mode'))) {
            update_post_meta($post->ID, '_geoopt_debug_prompts', [
                'captured_at'    => current_time('mysql'),
                'model'          => GEOOPT::get_option('model', ''),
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
            GEOOPT_Helper::update_seo($post, $response);
        }

        GEOOPT_Helper::set_geo_evaluation($post->ID, [
            'needs_review' => true,
            'validated_at' => '',
        ]);
        GEOOPT_Helper::insert_blocks($post, $response, !empty($attrs['rewrite_blocs']));
        GEOOPT_Helper::update_hash($post);

        $seo_title    = get_post_meta($post->ID, '_yoast_wpseo_title', true);
        $seo_metadesc = get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);

        $eval = [
            'has_summary'      => !empty($response['summary'] ?? ''),
            'has_faq'          => !empty($response['faq'] ?? []),
            'last_generated'   => current_time('mysql'),
            'validated_at'     => '',
            'model'            => GEOOPT::get_option('model'),
            'provider'         => GEOOPT::get_option('provider'),
            'needs_review'     => true,
            'is_outdated'      => false,
            'choices'          => sanitize_text_field((string) ($response['choices'] ?? '')),
            'has_discrepancy'  => !empty($response['discrepancies'] ?? ''),
            'discrepancy_txt'  => (string) ($response['discrepancies'] ?? ''),
            'has_seo_title'    => !empty($seo_title),
            'has_seo_metadesc' => !empty($seo_metadesc),
        ];

        return GEOOPT_Helper::set_geo_evaluation($post->ID, $eval);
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
}

new GEOOPT_Generation();
