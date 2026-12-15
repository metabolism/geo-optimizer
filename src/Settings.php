<?php

namespace GeoOptimizer;

if (!defined('ABSPATH')) {
    exit;
}

class Settings{


    public function __construct() {

        add_action( 'admin_menu', [$this, 'admin_menu'] );
        add_action( 'admin_init', [$this, 'admin_init'] );

        $plugin = plugin_basename( GEOOPT_FILE );

        add_filter( 'plugin_action_links_' . $plugin, [$this, 'plugin_action_links']);
        add_filter( 'network_admin_plugin_action_links_' . $plugin, [$this, 'plugin_action_links']);
    }


    /**
     * Add quick links to plugin list page
     */
    function plugin_action_links( $links ) {

        $links[] = '<a href="'.admin_url('options-general.php?page=geo-optimizer-options').'">'.__('Paramètres','geo-optimizer').'</a>';

        return $links;
    }

    private function get_registered_acf_blocks(): array {

        if (!function_exists('acf_get_block_types')) {
            return [];
        }

        $acf_blocks = [];
        $blocks = acf_get_block_types();

        foreach ($blocks as $name => $settings) {

            $block_name = str_starts_with($name, 'acf/') ? $name : 'acf/' . $name;
            $title = !empty($settings['title']) ? $settings['title'] : $name;
            $acf_blocks[$block_name] = $title . " ({$block_name})";
        }

        return $acf_blocks;
    }

    /**
     * @param $name
     * @param $selected
     * @return void
     */
    public function get_registered_acf_blocks_selector($name, $selected)
    {
        $registered_acf_blocks = $this->get_registered_acf_blocks();

        if (!empty($registered_acf_blocks)): ?>
            <select id="geo_<?php echo esc_attr($name); ?>" name="geoopt_settings[<?php echo esc_attr($name); ?>]" class="geo-select">
                <option value="">-- Sélectionnez un bloc ACF --</option>
                <?php foreach ($registered_acf_blocks as $block_name => $block_label): ?>
                    <option value="<?php echo esc_attr($block_name); ?>" <?php selected($selected, $block_name); ?>>
                        <?php echo esc_html($block_label); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <p class="geo-acf-warning">
                ⚠️ Aucun bloc ACF détecté sur ce site. Vérifiez qu'ils sont bien enregistrés via <code>acf_register_block_type()</code> ou <code>block.json</code>.
            </p>
            <input type="text" id="geo_<?php echo esc_attr($name); ?>" name="geoopt_settings[<?php echo esc_attr($name); ?>]" value="<?php echo esc_attr($selected); ?>" class="geo-input" placeholder="ex: acf/resume">
        <?php endif;
    }

    /**
     * Register and add settings
     */
    public function admin_init()
    {
        global $plugin_page, $pagenow;

        if( $plugin_page !== 'geo-optimizer-options' && $pagenow != 'options.php' )
            return;

        register_setting('geoopt_settings', 'geoopt_settings', [$this, 'sanitize']);

        $options = Plugin::get_option();

        $options = array_merge([
                'post_types'=>[],
                'model'=>'',
                'prompt'=>'',
                'provider'=>'',
                'style'=>'',
                'faq_count'=>4,
                'global_guidelines'=>'',
                'aws_region'=>'',
                'aws_access_key_id'=>'',
                'kb_id'=>'',
                'aws_secret_access_key'=>''
        ], $options);

        add_settings_section( 'geoopt_settings_section', '', function() use($options){

            $post_types = get_post_types( ['public'=>true], 'objects');
            unset($post_types['attachment']);

            $debug_mode = !empty($options['debug_mode']);
            $selected_types = $options['post_types'];
            $region = $options['aws_region'];
            $model = $options['model'];
            $style = $options['style'];
            $global_guidelines = $options['global_guidelines'];
            $faq_count = $options['faq_count'];
            $kb_id = $options['kb_id'];
            $has_access_key = !empty($options['aws_access_key_id']);
            $has_secret_key = !empty($options['aws_secret_access_key']);
            $summary_block_name = $options['summary_block_name']??'';
            $summary_block_position = $options['summary_block_position']??1;
            $acf_summary_field = $options['acf_summary_field']??'';
            $faq_block_name = $options['faq_block_name']??'';
            $faq_block_position = $options['faq_block_position']??-1;
            $faq_repeater_field = $options['acf_faq_repeater_field']??'';
            $acf_faq_q_field = $options['acf_faq_q_field']??'';
            $acf_faq_a_field = $options['acf_faq_a_field']??'';
            $markdown_negotiation = isset($options['enable_markdown_negotiation']) ? !empty($options['enable_markdown_negotiation']) : true;

            ?>
            <div class="wrap geo-settings-wrap">

                <!-- En-tête -->
                <div class="geo-header">
                    <div class="geo-header-title">
                        <div>
                            <h1><?=__('Geo Optimizer', 'geo-optimizer')?></h1>
                            <p class="geo-subtitle"><?=__('Génération de résumés, FAQ et analyse de cohérence éditoriale.', 'geo-optimizer')?></p>
                        </div>
                    </div>
                    <div class="geo-header-meta">
                        <span id="geo-llm-status-badge" class="geo-pill-status <?php echo ($has_access_key && $has_secret_key) ? 'is-checking' : 'is-warning'; ?>">
                            <?=($has_access_key && $has_secret_key) ? __('Vérification', 'geo-optimizer') : __('Configuration requise', 'geo-optimizer')?>
                        </span>
                    </div>
                </div>

                <!-- Carte 1 : Ciblage des contenus -->
                <div class="geo-card">
                    <div class="geo-card-header">
                        <h2>🎯 <?=__("Contenus ciblés (Assistant IA & Vector DB)", 'geo-optimizer')?></h2>
                        <p><?=__("Sélectionnez les types de publications synchronisés sur S3 / Vector DB et disposant de l'assistant GEO Optimizer dans l'éditeur. L'exposition Markdown (.md) reste active sur tous les contenus publics.", 'geo-optimizer')?></p>
                    </div>
                    <div class="geo-card-body">
                        <div class="geo-toggle-group">
                            <?php foreach ($post_types as $pt): ?>
                                <label class="geo-toggle-pill">
                                    <input type="checkbox" name="geoopt_settings[post_types][]" value="<?=esc_attr($pt->name)?>"<?php checked(in_array($pt->name, $selected_types)); ?>>
                                    <span class="geo-pill-label">
                                        <span class="dashicons <?php echo esc_attr($pt->menu_icon); ?>"></span>
                                        <?php echo esc_html($pt->labels->name); ?>
                                        <small>(<?php echo esc_html($pt->name); ?>)</small>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Carte 2 : AWS Bedrock Credentials -->
                <div class="geo-card">
                    <div class="geo-card-header">
                        <h2>🔐 <?=__("AWS Bedrock API", 'geo-optimizer')?></h2>
                        <p><?=__("Identifiants IAM chiffrés en base de données pour la communication avec Bedrock Runtime.", 'geo-optimizer')?></p>
                    </div>
                    <div class="geo-card-body">
                        <div class="geo-form-grid">

                            <div class="geo-field-row">
                                <label for="geo_aws_region"><?=__("Région AWS", 'geo-optimizer')?></label>
                                <div class="geo-field-input">
                                    <input type="text" id="geo_aws_region" name="geoopt_settings[aws_region]" value="<?php echo esc_attr($region); ?>" placeholder="ex: eu-west-1" class="geo-input">
                                    <small><?=__("Recommandé : <code>eu-west-1</code> ou <code>eu-west-3</code>", 'geo-optimizer')?>.</small>
                                </div>
                            </div>

                            <div class="geo-field-row">
                                <label for="geo_aws_access_key_id"><?=__("AWS Access Key ID", 'geo-optimizer')?></label>
                                <div class="geo-field-input">
                                    <div class="geo-input-icon-wrapper">
                                        <input type="password" id="geo_aws_access_key_id" name="geoopt_settings[aws_access_key_id]" value="<?php echo $has_access_key ? '••••••••••••••••' : ''; ?>" class="geo-input" autocomplete="new-password">
                                    </div>
                                </div>
                            </div>

                            <div class="geo-field-row">
                                <label for="geo_aws_secret_access_key"><?=__("AWS Secret Access Key", 'geo-optimizer')?></label>
                                <div class="geo-field-input">
                                    <div class="geo-input-icon-wrapper">
                                        <input type="password" id="geo_aws_secret_access_key" name="geoopt_settings[aws_secret_access_key]" value="<?php echo $has_secret_key ? '••••••••••••••••••••••••••••••••' : ''; ?>" class="geo-input" autocomplete="new-password">
                                    </div>
                                </div>
                            </div>

                            <div class="geo-field-row">
                                <label for="geo_kb_id"><?=__("Knowledge Base Id", 'geo-optimizer')?></label>
                                <div class="geo-field-input">
                                    <div class="geo-input-icon-wrapper">
                                        <input type="text" id="geo_kb_id" name="geoopt_settings[kb_id]" value="<?php echo esc_attr($kb_id); ?>" class="geo-input">
                                    </div>
                                </div>
                            </div>

                            <div class="geo-field-row">
                                <label for="geo_ds_id"><?=__("Data Source Id", 'geo-optimizer')?></label>
                                <div class="geo-field-input">
                                    <input type="text" id="geo_ds_id" name="geoopt_settings[ds_id]" value="<?php echo esc_attr($options['ds_id'] ?? ''); ?>" placeholder="ex: XXXXXXXXXX" class="geo-input">
                                </div>
                            </div>

                            <div class="geo-field-row">
                                <label for="geo_s3_bucket"><?=__("Bucket S3 (Transit KB)", 'geo-optimizer')?></label>
                                <div class="geo-field-input">
                                    <input type="text" id="geo_s3_bucket" name="geoopt_settings[s3_bucket]" value="<?php echo esc_attr($options['s3_bucket'] ?? ''); ?>" placeholder="ex: my-rag-kb-bucket" class="geo-input">
                                    <small><?=__("Préfixe verrouillé sur <code>pages/</code> conformément à la politique IAM.", 'geo-optimizer')?></small>
                                </div>
                            </div>

                            <div class="geo-field-row">
                                <label for="geo_prod_host"><?=__("Domaine de production (optionnel)", 'geo-optimizer')?></label>
                                <div class="geo-field-input">
                                    <input type="text" id="geo_prod_host" name="geoopt_settings[prod_host]" value="<?php echo esc_attr($options['prod_host'] ?? ''); ?>" placeholder="ex: www.example.com (utile uniquement en local/staging)" class="geo-input">
                                    <small><?=__("Laissez vide en production. Permet de réécrire les URLs locales lors des tests.", 'geo-optimizer')?></small>
                                </div>
                            </div>

                        </div>
                    </div>
                </div>

                <!-- Carte 3 : Modèle LLM -->
                <div class="geo-card">
                    <div class="geo-card-header">
                        <h2>🤖 <?=__("Modèle de langage", 'geo-optimizer')?></h2>
                        <p><?=__("Modèle utilisé pour générer la synthèse, la FAQ et détecter les divergences.", 'geo-optimizer')?></p>
                    </div>
                    <div class="geo-card-body">
                        <div class="geo-field-row">
                            <label for="geo_model"><?=__("Modèle Bedrock", 'geo-optimizer')?></label>
                            <div class="geo-field-input">
                                <input type="text" id="geo_model" name="geoopt_settings[model]" value="<?=esc_attr($model)?>" placeholder="ex: eu.anthropic.claude-sonnet-4-6" class="geo-input">
                                <small>
                                    <?=__("Entrez l'identifiant exact fourni par AWS.", 'geo-optimizer')?>
                                    <a href="https://docs.aws.amazon.com/bedrock/latest/userguide/model-cards.html" target="_blank"><?=__("Consulter la liste officielle des modèles AWS Bedrock", 'geo-optimizer')?></a>
                                </small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Carte 4 : Prompt -->
                <div class="geo-card">
                    <div class="geo-card-header">
                        <h2>📝 <?=__("Configuration du Prompt", 'geo-optimizer')?></h2>
                        <p><?=__("Définissez les instructions de base envoyées au LLM pour la génération du résumé et de la FAQ.", 'geo-optimizer')?></p>
                    </div>
                    <div class="geo-card-body">
                        <div class="geo-field-row">
                            <label for="geo_style">
                                <?=__("Style", 'geo-optimizer')?>
                            </label>
                            <div class="geo-field-input">
                                <input type="text" id="geo_style" name="geoopt_settings[style]" value="<?=esc_attr($style)?>" placeholder="ex: ton clair, professionnel et synthétique" class="geo-input" maxlength="50">
                            </div>
                        </div>
                        <div class="geo-field-row">
                            <label for="geo_global_guidelines">
                                <?=__("Consignes permanentes", 'geo-optimizer')?>
                            </label>
                            <div class="geo-field-input">
                                <input type="text" id="geo_global_guidelines" name="geoopt_settings[global_guidelines]" value="<?=esc_attr($global_guidelines)?>" placeholder="ex: Ne jamais utiliser de jargon anglophone" class="geo-input" maxlength="100">
                            </div>
                        </div>
                        <div class="geo-field-row">
                            <label for="geo_faq_count">
                                <?=__("Nombre de questions FAQ", 'geo-optimizer')?>
                            </label>
                            <div class="geo-field-input">
                                <input type="number" id="geo_faq_count" name="geoopt_settings[faq_count]" value="<?=esc_attr($faq_count)?>" class="geo-input" min="1" max="10">
                            </div>
                        </div>
                        <div class="geo-field-row geo-field-row--bordered">
                            <label for="geo_enable_markdown_negotiation">
                                <?= __("Exposition Markdown (Agents IA)", 'geo-optimizer') ?>
                                <small><?= __("Active la négociation HTTP (Accept: text/markdown), l’URL .md et la balise <link rel=\"alternate\" type=\"text/markdown\">. À désactiver uniquement si votre CDN ignore l’en-tête Vary: Accept.", 'geo-optimizer') ?></small>
                            </label>
                            <div class="geo-field-input">
                                <label class="geo-toggle-pill">
                                    <input type="checkbox"
                                           id="geo_enable_markdown_negotiation"
                                           name="geoopt_settings[enable_markdown_negotiation]"
                                           value="1"
                                            <?php checked($markdown_negotiation); ?>>
                                    <span class="geo-pill-label">
                                        <span class="dashicons dashicons-media-text"></span>
                                        <?= __("Servir le Markdown aux agents IA (llms.txt v2.1)", 'geo-optimizer') ?>
                                    </span>
                                </label>
                            </div>
                        </div>
                        <div class="geo-field-row geo-field-row--bordered">
                            <label for="geo_debug_mode">
                                <?= __("Mode Debug (Prompts LLM)", 'geo-optimizer') ?>
                                <small><?= __("Affiche dans chaque post les 2 prompts exacts envoyés au LLM. La désactivation purge automatiquement ces métadonnées.", 'geo-optimizer') ?></small>
                            </label>
                            <div class="geo-field-input">
                                <label class="geo-toggle-pill">
                                    <input type="checkbox" id="geo_debug_mode" name="geoopt_settings[debug_mode]" value="1" <?php checked($debug_mode); ?>>
                                    <span class="geo-pill-label">
                                        <span class="dashicons dashicons-admin-tools"></span>
                                        <?= __("Activer le suivi des prompts", 'geo-optimizer') ?>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Carte 5 : Mapping des Blocs Gutenberg / ACF -->
                <div class="geo-card">
                    <div class="geo-card-header">
                        <h2>🧱 Format & Mapping des Blocs</h2>
                        <p>Déterminez la structure des blocs insérés dans Gutenberg lors de la génération.</p>
                    </div>
                    <div class="geo-card-body">
                        <!-- Options spécifiques ACF Résumé (masquées si mode natif) -->
                        <div id="geo-acf-summary-settings" class="geo-conditional-block">
                            <div class="geo-field-row">
                                <label for="geo_summary_block_name">Nom du bloc ACF Résumé</label>
                                <div class="geo-field-input">
                                    <?php $this->get_registered_acf_blocks_selector('summary_block_name', $summary_block_name); ?>
                                </div>
                            </div>
                            <div class="geo-field-row">
                                <label for="geo_acf_summary_field">Clé du champ Résumé (name)</label>
                                <div class="geo-field-input">
                                    <input type="text" id="geo_acf_summary_field" name="geoopt_settings[acf_summary_field]" value="<?php echo esc_attr($acf_summary_field); ?>" placeholder="ex: resume_texte" class="geo-input">
                                </div>
                            </div>
                            <div class="geo-field-row">
                                <label for="geo_acf_summary_position">Position</label>
                                <div class="geo-field-input">
                                    <input type="number" min="-10" id="geo_acf_summary_position" name="geoopt_settings[acf_summary_position]" value="<?php echo esc_attr($summary_block_position); ?>" class="geo-input">
                                    <small><code>0</code> = tout en haut (avant le Hero), <code>1</code> = sous le 1er bloc (sous le Hero), <code>-1</code> = tout en bas.</small>
                                </div>
                            </div>
                        </div>

                        <hr class="geo-card-divider">

                        <!-- Options spécifiques ACF FAQ -->
                        <div id="geo-acf-faq-settings" class="geo-conditional-block">
                            <div class="geo-field-row">
                                <label for="geo_faq_block_name">Nom du bloc ACF FAQ</label>
                                <div class="geo-field-input">
                                    <?php $this->get_registered_acf_blocks_selector('faq_block_name', $faq_block_name); ?>
                                </div>
                            </div>
                            <div class="geo-field-row">
                                <label for="geo_acf_faq_repeater_field">Nom du répéteur FAQ</label>
                                <div class="geo-field-input">
                                    <input type="text" id="geo_acf_faq_repeater_field" name="geoopt_settings[acf_faq_repeater_field]" value="<?php echo esc_attr($faq_repeater_field); ?>" placeholder="ex: faq_items" class="geo-input">
                                </div>
                            </div>
                            <div class="geo-field-row">
                                <label for="geo_acf_faq_q_field">Sous-champ Question / Réponse</label>
                                <div class="geo-field-input geo-field-input--pair">
                                    <input type="text" id="geo_acf_faq_q_field" name="geoopt_settings[acf_faq_q_field]" value="<?php echo esc_attr($acf_faq_q_field); ?>" placeholder="ex: question" class="geo-input geo-input--half">
                                    <input type="text" id="geo_acf_faq_a_field" name="geoopt_settings[acf_faq_a_field]" value="<?php echo esc_attr($acf_faq_a_field); ?>" placeholder="ex: reponse" class="geo-input geo-input--half">
                                </div>
                            </div>
                            <div class="geo-field-row">
                                <label for="geo_acf_faq_position">Position</label>
                                <div class="geo-field-input">
                                    <input type="number" min="-10" id="geo_acf_faq_position" name="geoopt_settings[acf_faq_position]" value="<?php echo esc_attr($faq_block_position); ?>" class="geo-input">
                                    <small><code>-1</code> = tout à la fin de la page.</small>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
            <?php
        },'geoopt_settings-admin');
    }

    /**
     * Options page callback
     */
    public function create_admin_page()
    {
        ?>
        <div class="wrap">
            <form method="post" action="options.php">
                <?php
                // This prints out all hidden setting fields
                settings_fields( 'geoopt_settings' );
                do_settings_sections( 'geoopt_settings-admin' );
                submit_button(__('Enregistrer les réglages', 'geo-optimizer'));
                ?>
            </form>
        </div>
        <?php
    }

    /**
     * Add options page
     */
    public function admin_menu()
    {
        // This page will be under "Settings"
        add_options_page(
                __('Geo optimizer settings', 'geo-optimizer'),
                __('Geo optimizer', 'geo-optimizer'),
                'manage_options',
                'geo-optimizer-options',
                [$this, 'create_admin_page']
        );
    }

    /**
     * Sanitize each setting field as needed
     *
     * @param array $input Contains all settings fields as array keys
     * @return array
     */
    public function sanitize( $input )
    {
        $new_input = [];

        $new_input['aws_region'] = sanitize_text_field( $input['aws_region']??'' );

        if(!str_starts_with($input['aws_access_key_id'] ?? '', '••'))
            $new_input['aws_access_key_id'] = Helper::encrypt_secret(sanitize_text_field( $input['aws_access_key_id']??'' ));
        else
            $new_input['aws_access_key_id'] = Plugin::get_option('aws_access_key_id');

        if(!str_starts_with($input['aws_secret_access_key'] ?? '', '••'))
            $new_input['aws_secret_access_key'] = Helper::encrypt_secret(sanitize_text_field( $input['aws_secret_access_key']??'' ));
        else
            $new_input['aws_secret_access_key'] = Plugin::get_option('aws_secret_access_key');

        $was_debug = !empty(Plugin::get_option('debug_mode'));
        $is_debug  = !empty($input['debug_mode']);

        $new_input['debug_mode'] = $is_debug ? 1 : 0;

        // Si le mode debug vient d'être désactivé (ou est inactif), on purge toutes les postmeta de debug
        if ($was_debug && !$is_debug) {
            delete_post_meta_by_key('_geoopt_debug_prompts');
        }

        $new_input['enable_markdown_negotiation'] = !empty($input['enable_markdown_negotiation']) ? 1 : 0;
        $new_input['kb_id'] = sanitize_text_field($input['kb_id']??'');
        $new_input['provider'] = sanitize_text_field('AWS Bedrock');
        $new_input['model'] = sanitize_text_field($input['model']??'');
        $new_input['style'] = sanitize_text_field($input['style']??'');
        $new_input['global_guidelines'] = sanitize_text_field($input['global_guidelines']??'');

        $new_input['ds_id']     = sanitize_text_field($input['ds_id'] ?? '');
        $new_input['s3_bucket'] = sanitize_text_field($input['s3_bucket'] ?? '');
        $new_input['s3_prefix'] = 'pages/';
        $new_input['prod_host'] = sanitize_text_field($input['prod_host'] ?? '');

        $new_input['summary_block_position'] = intval($input['acf_summary_position'] ?? ($input['summary_block_position'] ?? 1));
        $new_input['faq_block_position']     = intval($input['acf_faq_position'] ?? ($input['faq_block_position'] ?? -1));

        $new_input['summary_block_name'] = sanitize_text_field($input['summary_block_name']??'');
        $new_input['acf_summary_field'] = sanitize_text_field($input['acf_summary_field']??'');
        $new_input['faq_block_name'] = sanitize_text_field($input['faq_block_name']??'');
        $new_input['acf_faq_repeater_field'] = sanitize_text_field($input['acf_faq_repeater_field']??'');
        $new_input['acf_faq_q_field'] = sanitize_text_field($input['acf_faq_q_field']??'');
        $new_input['acf_faq_a_field'] = sanitize_text_field($input['acf_faq_a_field']??'');

        $new_input['faq_count'] = intval($input['faq_count']??4);

        $new_input['post_types'] = array_values(array_map('sanitize_key', (array) ($input['post_types'] ?? [])));

        delete_transient('geo_opt_llmstxt_' . get_current_blog_id());

        return $new_input;
    }
}
