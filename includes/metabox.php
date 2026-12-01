<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Metabox{

    private $ai_disclosure_levels = [
            ''               => 'Non spécifié',
            'human-only'     => '100% Rédaction humaine',
            'ai-assisted'    => 'Assisté par IA (Relecture humaine)',
            'ai-autonomous'  => 'Génération 100% autonome',
    ];

    public function __construct()
    {
        if( !is_admin() || !GEOOPT::is_enabled() )
            return;

        add_action('add_meta_boxes', [$this, 'add_meta_boxes'] );
        add_action('save_post', [$this, 'verify_blocks_on_save'], 20, 2);
    }

    /**
     *
     */
    public function verify_blocks_on_save($post_id, $post) {

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            return;

        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id))
            return;

        if (!in_array($post->post_type, GEOOPT::get_option('post_types'), true))
            return;

        if ( isset($_POST['geo_opt_nonce']) && current_user_can('edit_post', $post_id) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['geo_opt_nonce'])), 'geo_opt_save_action')) {

            $geo_ai_disclosure_level = sanitize_key($_POST['geo_ai_disclosure_level']??false);

            if( $geo_ai_disclosure_level and isset($this->ai_disclosure_levels[$geo_ai_disclosure_level]) )
                update_post_meta($post_id,'geo_ai_disclosure_level', $geo_ai_disclosure_level);

            $geo_custom_prompt = sanitize_textarea_field($_POST['geo_custom_prompt']??'');
            update_post_meta($post_id,'_geo_custom_prompt', $geo_custom_prompt);

            $geo_include_in_llmstxt = boolval($_POST['geo_include_llmstxt']??'');
            update_post_meta($post_id,'_geo_include_in_llmstxt', $geo_include_in_llmstxt);
        }

        // 3. Récupérer les noms des blocs configurés
        $summary_block_name = GEOOPT::get_option('summary_block_name');
        $faq_block_name     = GEOOPT::get_option('faq_block_name');

        // 4. Analyser les blocs du post_content
        $blocks = parse_blocks($post->post_content);

        $has_summary = false;
        $has_faq     = false;

        foreach ($blocks as $block) {

            if ($block['blockName'] === $summary_block_name)
                $has_summary = true;

            if ($block['blockName'] === $faq_block_name)
                $has_faq = true;
        }

        $seo_title = get_post_meta($post_id, '_yoast_wpseo_title', true);
        $seo_metadesc = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        $saved_hash = GEOOPT_Helper::get_hash($post);
        $current_hash = GEOOPT_Helper::generate_hash($post);

        $eval = [
                'has_summary'=>$has_summary,
                'has_faq'=>$has_faq,
                'has_seo_title'=>!empty($seo_title),
                'has_seo_metadesc'=>!empty($seo_metadesc),
                'is_outdated'=>$saved_hash!=$current_hash
        ];

        GEOOPT_Helper::set_geo_evaluation($post_id, $eval);
    }

    /**
     * @return void
     */
    public function add_meta_boxes() {

        foreach (GEOOPT::get_option('post_types', []) as $post_type){

            add_meta_box(
                    'geoopt_calculator',
                    __( 'GEO Optimizer', 'geo-optimizer' ),
                    [$this, 'add_meta_box'],
                    $post_type,
                    'side',
                    'high'
            );
        }
    }


    /**
     * @return void
     */
    public function add_meta_box(){

        $post = get_post();

        // Évaluation de l'état actuel de la page via le helper
        $eval = get_geo_evaluation($post->ID);
        $current_level = GEOOPT::get_disclosure_level($post->ID);
        $geo_custom_prompt = get_post_meta($post->ID, '_geo_custom_prompt', true);
        $geo_include_in_llmstxt = get_post_meta($post->ID, '_geo_include_in_llmstxt', true);

        $vector_synced_at = get_post_meta($post->ID, '_geoopt_vector_synced_at', true);
        $saved_vector_hash = get_post_meta($post->ID, '_geoopt_vector_hash', true);
        $is_indexable = GEOOPT_Vector_Indexer::is_indexable($post);

        $vector_status = 'missing'; // 'valid' | 'outdated' | 'missing' | 'excluded'

        if (!$is_indexable) {
            $vector_status = 'excluded';
        } elseif ($vector_synced_at) {
            $title    = html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url      = get_permalink($post);
            $markdown = GEOOPT_Vector_Indexer::build_post_markdown($post);
            $current_v_hash = md5($title . '|' . $url . '|' . $markdown);

            $vector_status = ($saved_vector_hash === $current_v_hash) ? 'valid' : 'outdated';
        }

        wp_nonce_field('geo_opt_save_action', 'geo_opt_nonce');

        ?>
        <div class="geo-sidebar-wrapper">

            <div class="geo-disclosure-box">
                <label for="geo_ai_disclosure_level" class="geo-disclosure-label">
                    <span class="dashicons dashicons-admin-site-alt3"></span>
                    <span>Transparence IA (AI Disclosure) :</span>
                </label>

                <select id="geo_ai_disclosure_level" name="geo_ai_disclosure_level" class="geo-disclosure-select">
                    <?php foreach ($this->ai_disclosure_levels as $val => $label): ?>
                        <option value="<?php echo esc_attr($val); ?>" <?php selected($current_level, $val); ?>>
                            <?php echo esc_html($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <p class="geo-disclosure-help">
                    Niveau transmis aux robots (Schema.org / JSON-LD) pour garantir l'attribution humaine.
                </p>
            </div>

            <!-- Alerte de Relecture en attente -->
            <?php if ($eval['needs_review']): ?>
                <div class="geo-notice-box geo-notice-warning">
                    <strong>Relecture requise</strong>
                    <p>Des blocs ont été générés et doivent être validés avant publication définitive.</p>
                    <button type="button" class="button button-small" id="btn-geo-validate-review">
                        <span class="dashicons dashicons-yes"></span> Valider la relecture
                    </button>
                </div>
            <?php endif; ?>

            <!-- Alertes & Statuts -->
            <div class="geo-status-checklist">
                <a href="#" data-target-block="<?php echo esc_attr(GEOOPT::get_option('summary_block_name')); ?>" class="geo-check-item <?php echo $eval['has_summary'] ? 'is-valid' : 'is-missing'; ?>">
                    <span class="dashicons <?php echo $eval['has_summary'] ? 'dashicons-yes-alt' : 'dashicons-dismiss'; ?>"></span>
                    Bloc Résumé
                </a>
                <a href="#" data-target-block="<?php echo esc_attr(GEOOPT::get_option('faq_block_name')); ?>" class="geo-check-item <?php echo $eval['has_faq'] ? 'is-valid' : 'is-missing'; ?>">
                    <span class="dashicons <?php echo $eval['has_faq'] ? 'dashicons-yes-alt' : 'dashicons-dismiss'; ?>"></span>
                    Bloc FAQ
                </a>
                <div class="geo-check-item <?php echo $eval['has_seo_title'] && $eval['has_seo_metadesc'] ? 'is-valid' : 'is-missing'; ?>">
                    <span class="dashicons <?php echo $eval['has_seo_title'] && $eval['has_seo_metadesc'] ? 'dashicons-yes-alt' : 'dashicons-dismiss'; ?>"></span>
                    Titre et meta description
                </div>
                <?php
                $v_class = match ($vector_status) {
                    'valid'    => 'is-valid',
                    'outdated' => 'is-warning',
                    default    => 'is-missing',
                };
                $v_icon = match ($vector_status) {
                    'valid'    => 'dashicons-yes-alt',
                    'outdated' => 'dashicons-warning',
                    'excluded' => 'dashicons-hidden',
                    default    => 'dashicons-dismiss',
                };
                $v_label = match ($vector_status) {
                    'valid'    => 'Vector DB à jour',
                    'outdated' => 'Vector DB à resynchroniser',
                    'excluded' => 'Non indexable (brouillon / noindex)',
                    default    => 'Absent de la Vector DB',
                };
                ?>
                <div class="geo-check-item <?= esc_attr($v_class) ?>" title="<?= $vector_synced_at ? esc_attr('Dernière synchro : ' . date_i18n('d/m/Y H:i', strtotime($vector_synced_at))) : '' ?>">
                    <span class="dashicons <?= esc_attr($v_icon) ?>"></span>
                    <?= esc_html($v_label) ?>

                    <?php if ($is_indexable && $vector_status !== 'valid' && !empty(GEOOPT::get_option('ds_id'))): ?>
                        <button type="button" class="button-link" id="btn-geo-sync-single" style="font-size:11px; text-decoration:underline;">
                            Synchroniser
                        </button>
                    <?php endif; ?>
                </div>
                <?php if ($vector_synced_at): ?>
                    <div class="geo-last-generated" style="margin-top: 4px;">
                        Dernière synchro Vector DB : <?php echo esc_html(date_i18n('d/m/Y H:i', strtotime($vector_synced_at))); ?>
                    </div>
                <?php endif; ?>

                <?php if ($eval['is_outdated'] && $eval['last_generated']): ?>
                    <div class="geo-check-item is-warning">
                        <span class="dashicons dashicons-warning"></span>
                        Contenu modifié depuis la dernière analyse
                    </div>
                <?php endif; ?>
            </div>

            <!-- Alerte Divergence détectée -->
            <?php if ($eval['has_discrepancy']): ?>
                <div class="geo-notice-box geo-notice-danger">
                    <strong>Divergence détectée</strong>
                    <p><?php echo esc_html($eval['discrepancy_txt']); ?></p>
                </div>
            <?php endif; ?>

            <hr style="margin: 15px 0; border: 0; border-top: 1px solid #dcdcde;">

            <!-- Formulaire de déclenchement -->
            <div class="geo-action-box">
                <label for="geo_custom_prompt"><strong>Consigne spécifique (optionnel) :</strong></label>
                <textarea id="geo_custom_prompt" name="geo_custom_prompt" rows="3" placeholder="Ex: Mets l'accent sur les dates clés ou les aspects régionaux..." style="width:100%; margin: 6px 0 10px; font-size:12px;"><?=$geo_custom_prompt?></textarea>

                <div class="geo-checkbox-row" >
                    <label for="geo_update_seo_meta">
                        <input type="checkbox" id="geo_update_seo_meta" name="geo_update_seo_meta" value="1">
                        <span>Optimiser le titre et la meta description SEO</span>
                    </label>
                </div>

                <div class="geo-checkbox-row" >
                    <label for="geo_include_llmstxt">
                        <input type="checkbox" id="geo_include_llmstxt" name="geo_include_llmstxt" value="1" <?php if ($geo_include_in_llmstxt): ?>checked<?php endif;?>>
                        <span>Inclure cette page dans le llms.txt</span>
                    </label>
                </div>

                <?php if ($eval['has_summary']||$eval['has_faq']): ?>
                    <div class="geo-checkbox-row" >
                        <label for="geo_update_rewrite_blocs">
                            <input type="checkbox" id="geo_update_rewrite_blocs" name="geo_update_rewrite_blocs" value="1">
                            <span>Regenerer les blocs résumé et FAQ</span>
                        </label>
                    </div>
                <?php endif; ?>

                <button type="button" class="button button-primary button-large" id="btn-geo-trigger-generation" style="width: 100%;">
                    Lancer la génération
                </button>

                <!-- Spinner / Loader de progression -->
                <div id="geo-generation-spinner" style="display:none; text-align:center; margin-top: 10px; color: #50575e;">
                    <span class="spinner is-active" style="float:none; margin: 0 5px 0 0;"></span>
                    <span style="font-size: 12px;">Interrogation Bedrock en cours...</span>
                </div>
            </div>

            <?php if ($eval['last_generated']): ?>
                <div class="geo-last-generated">
                    Dernière génération : <?php echo esc_html(date_i18n('d/m/Y H:i', strtotime($eval['last_generated']))); ?>
                </div>
            <?php endif; ?>

        </div>
        <?php
    }
}

new GEOOPT_Metabox();
