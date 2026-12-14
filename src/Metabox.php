<?php

namespace GeoOptimizer;

use GeoOptimizer\Service\Evaluation;
use GeoOptimizer\Service\VectorIndexer;

if (!defined('ABSPATH')) {
    exit;
}

class Metabox
{
    private array $ai_disclosure_levels = [
        ''              => 'Non spécifié',
        'human-only'    => '100% Rédaction humaine',
        'ai-assisted'   => 'Assisté par IA (Relecture humaine)',
        'ai-autonomous' => 'Génération 100% autonome',
    ];

    public function __construct()
    {
        if (!is_admin() || !Plugin::is_enabled()) {
            return;
        }

        add_action('add_meta_boxes', [$this, 'add_meta_boxes']);
        add_action('save_post', [$this, 'verify_blocks_on_save'], 20, 2);
        add_action('wp_ajax_geo_opt_toggle_llmstxt', [$this, 'ajax_toggle_llmstxt']);
    }

    /**
     * AJAX : Sauvegarde immédiate de l'opt-in /llms.txt sans attendre la mise à jour complète du post.
     */
    public function ajax_toggle_llmstxt(): void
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

        $include = filter_var($_POST['include'] ?? false, FILTER_VALIDATE_BOOLEAN);

        update_post_meta($post_id, '_geo_include_in_llmstxt', $include ? '1' : '');
        Evaluation::set($post_id, ['include_in_llmstxt' => $include]);
        Plugin::instance()->service(LlmsTxt::class)->flush_llmstxt_cache();

        wp_send_json_success(['include_in_llmstxt' => $include]);
    }

    public function verify_blocks_on_save($post_id, $post): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        if (!in_array($post->post_type, (array) Plugin::get_option('post_types', []), true)) {
            return;
        }

        if (
            isset($_POST['geo_opt_nonce'])
            && current_user_can('edit_post', $post_id)
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['geo_opt_nonce'])), 'geo_opt_save_action')
        ) {
            $geo_ai_disclosure_level = sanitize_key(wp_unslash($_POST['geo_ai_disclosure_level'] ?? ''));

            if (array_key_exists($geo_ai_disclosure_level, $this->ai_disclosure_levels)) {
                update_post_meta($post_id, 'geo_ai_disclosure_level', $geo_ai_disclosure_level);
            }

            $geo_custom_prompt = sanitize_textarea_field(wp_unslash($_POST['geo_custom_prompt'] ?? ''));
            update_post_meta($post_id, '_geo_custom_prompt', $geo_custom_prompt);

            $geo_include_in_llmstxt = !empty($_POST['geo_include_llmstxt']) ? '1' : '';
            update_post_meta($post_id, '_geo_include_in_llmstxt', $geo_include_in_llmstxt);
        }

        $summary_block_name = Plugin::get_option('summary_block_name');
        $faq_block_name     = Plugin::get_option('faq_block_name');

        $blocks      = parse_blocks($post->post_content);
        $has_summary = false;
        $has_faq     = false;

        foreach ($blocks as $block) {
            if ($block['blockName'] === $summary_block_name) {
                $has_summary = true;
            }
            if ($block['blockName'] === $faq_block_name) {
                $has_faq = true;
            }
        }

        $seo_title    = get_post_meta($post_id, '_yoast_wpseo_title', true);
        $seo_metadesc = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        $saved_hash   = Evaluation::get_hash($post);
        $current_hash = Evaluation::generate_hash($post);

        Evaluation::set($post_id, [
            'has_summary'        => $has_summary,
            'has_faq'            => $has_faq,
            'has_seo_title'      => !empty($seo_title),
            'has_seo_metadesc'   => !empty($seo_metadesc),
            'include_in_llmstxt' => (bool) get_post_meta($post_id, '_geo_include_in_llmstxt', true),
            'is_outdated'        => $saved_hash != $current_hash,
        ]);
    }

    public function add_meta_boxes(): void
    {
        foreach ((array) Plugin::get_option('post_types', []) as $post_type) {
            add_meta_box(
                'geoopt_calculator',
                __('GEO Optimizer', 'geo-optimizer'),
                [$this, 'add_meta_box'],
                $post_type,
                'side',
                'high'
            );
        }
    }

    public function add_meta_box(): void
    {
        $post = get_post();

        $eval                   = Evaluation::get($post->ID);
        $current_level          = Plugin::get_disclosure_level($post->ID);
        $geo_custom_prompt      = get_post_meta($post->ID, '_geo_custom_prompt', true);
        $geo_include_in_llmstxt = get_post_meta($post->ID, '_geo_include_in_llmstxt', true);

        $vector_synced_at = get_post_meta($post->ID, '_geoopt_vector_synced_at', true);
        $is_indexable     = VectorIndexer::is_indexable($post);

        if (!$is_indexable) {
            $vector_status = 'excluded';
        } elseif (!empty($vector_synced_at)) {
            $vector_status = 'valid';
        } else {
            $vector_status = 'missing';
        }

        wp_nonce_field('geo_opt_save_action', 'geo_opt_nonce');
        ?>
        <div class="geo-sidebar-wrapper">

            <!-- 1. Transparence IA -->
            <div class="geo-disclosure-box">
                <label for="geo_ai_disclosure_level" class="geo-disclosure-label" title="Niveau transmis aux robots (Schema.org / JSON-LD) pour garantir l'attribution humaine.">
                    <span class="dashicons dashicons-admin-site-alt3"></span>
                    <span>Transparence IA :</span>
                </label>

                <select id="geo_ai_disclosure_level" name="geo_ai_disclosure_level" class="geo-disclosure-select">
                    <?php foreach ($this->ai_disclosure_levels as $val => $label): ?>
                        <option value="<?php echo esc_attr($val); ?>" <?php selected($current_level, $val); ?>>
                            <?php echo esc_html($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- 2. Alerte Relecture requise -->
            <?php if ($eval['needs_review']): ?>
                <div class="geo-notice-box geo-notice-warning">
                    <div class="geo-notice-header">
                        <strong>Relecture requise</strong>
                        <button type="button" class="button button-small" id="btn-geo-validate-review">
                            <span class="dashicons dashicons-yes geo-icon-inline"></span> Valider
                        </button>
                    </div>
                    <p class="geo-notice-text">Les blocs générés restent masqués au public jusqu'à validation.</p>
                </div>
            <?php endif; ?>

            <!-- 3. Checklist d'état -->
            <div class="geo-status-checklist">
                <a href="#" data-target-block="<?php echo esc_attr(Plugin::get_option('summary_block_name')); ?>" class="geo-check-item <?php echo $eval['has_summary'] ? 'is-valid' : 'is-missing'; ?>">
                    <span class="dashicons <?php echo $eval['has_summary'] ? 'dashicons-yes-alt' : 'dashicons-dismiss'; ?>"></span>
                    <span>Bloc Résumé</span>
                </a>
                <a href="#" data-target-block="<?php echo esc_attr(Plugin::get_option('faq_block_name')); ?>" class="geo-check-item <?php echo $eval['has_faq'] ? 'is-valid' : 'is-missing'; ?>">
                    <span class="dashicons <?php echo $eval['has_faq'] ? 'dashicons-yes-alt' : 'dashicons-dismiss'; ?>"></span>
                    <span>Bloc FAQ</span>
                </a>
                <div class="geo-check-item <?php echo $eval['has_seo_title'] && $eval['has_seo_metadesc'] ? 'is-valid' : 'is-missing'; ?>">
                    <span class="dashicons <?php echo $eval['has_seo_title'] && $eval['has_seo_metadesc'] ? 'dashicons-yes-alt' : 'dashicons-dismiss'; ?>"></span>
                    <span>Titre et meta description</span>
                </div>

                <?php
                $v_class = match ($vector_status) {
                    'valid' => 'is-valid',
                    default => 'is-missing',
                };
                $v_icon = match ($vector_status) {
                    'valid'    => 'dashicons-yes-alt',
                    'excluded' => 'dashicons-hidden',
                    default    => 'dashicons-dismiss',
                };
                $v_label = match ($vector_status) {
                    'valid'    => 'Vector DB à jour',
                    'excluded' => 'Non indexable (brouillon / noindex)',
                    default    => 'Absent de la Vector DB',
                };
                ?>
                <div class="geo-check-item <?= esc_attr($v_class) ?>" title="<?= $vector_synced_at ? esc_attr('Dernière synchro : ' . date_i18n('d/m/Y H:i', strtotime($vector_synced_at))) : '' ?>">
                    <span class="dashicons <?= esc_attr($v_icon) ?>"></span>
                    <span class="geo-flex-1"><?= esc_html($v_label) ?></span>

                    <?php if ($is_indexable && !empty(Plugin::get_option('s3_bucket')) && current_user_can('edit_post', $post->ID)): ?>
                        <button type="button" class="button-link geo-sync-single-link" id="btn-geo-sync-single">
                            <?= $vector_status === 'valid' ? 'Resynchroniser' : 'Synchroniser' ?>
                        </button>
                    <?php endif; ?>
                </div>

                <?php if ($eval['is_outdated'] && $eval['last_generated']): ?>
                    <div class="geo-check-item is-warning">
                        <span class="dashicons dashicons-warning"></span>
                        <span>Contenu modifié depuis la dernière analyse</span>
                    </div>
                <?php endif; ?>
            </div>

            <!-- 4. Alerte Divergence détectée -->
            <?php if ($eval['has_discrepancy']): ?>
                <div class="geo-notice-box geo-notice-danger">
                    <strong>Divergence détectée</strong>
                    <p class="geo-mb-0"><?php echo esc_html($eval['discrepancy_txt']); ?></p>
                </div>
            <?php endif; ?>

            <hr class="geo-sidebar-divider">

            <!-- 5. Options & Déclenchement -->
            <div class="geo-action-box">
                <div class="geo-checkbox-row">
                    <label for="geo_update_seo_meta">
                        <input type="checkbox" id="geo_update_seo_meta" name="geo_update_seo_meta" value="1">
                        <span>Optimiser titre & meta description SEO</span>
                    </label>
                </div>

                <div class="geo-checkbox-row">
                    <label for="geo_include_llmstxt">
                        <input type="checkbox" id="geo_include_llmstxt" name="geo_include_llmstxt" value="1" <?php checked((bool) $geo_include_in_llmstxt); ?>>
                        <span>Inclure cette page dans le <code>llms.txt</code></span>
                    </label>
                </div>

                <?php if ($eval['has_summary'] || $eval['has_faq']): ?>
                    <div class="geo-checkbox-row">
                        <label for="geo_update_rewrite_blocs">
                            <input type="checkbox" id="geo_update_rewrite_blocs" name="geo_update_rewrite_blocs" value="1">
                            <span>Régénérer les blocs résumé et FAQ</span>
                        </label>
                    </div>
                <?php endif; ?>

                <details class="geo-advanced-prompt" <?= !empty($geo_custom_prompt) ? 'open' : '' ?>>
                    <summary>Consigne spécifique (optionnel)</summary>
                    <textarea id="geo_custom_prompt" name="geo_custom_prompt" rows="3" placeholder="Ex: Mets l'accent sur les dates clés ou les aspects régionaux..."><?= esc_textarea($geo_custom_prompt) ?></textarea>
                </details>

                <button type="button" class="button button-primary button-large geo-btn-generate" id="btn-geo-trigger-generation">
                    Lancer la génération
                </button>

                <div id="geo-generation-spinner" class="geo-generation-spinner">
                    <div class="geo-progress-track geo-progress-track--attached">
                        <div id="geo-generation-progress-bar" class="geo-progress-bar"></div>
                    </div>
                    <div class="geo-gen-progress-header">
                        <span class="spinner is-active"></span>
                        <span id="geo-generation-status-label">Analyse IA en cours...</span>
                    </div>
                </div>
            </div>

            <!-- 6. Pied de métabox : horodatages regroupés -->
            <?php if ($eval['last_generated'] || $vector_synced_at): ?>
                <div class="geo-last-generated">
                    <?php if ($eval['last_generated']): ?>
                        <div>Généré le <?php echo esc_html(date_i18n('d/m/Y à H:i', strtotime($eval['last_generated']))); ?></div>
                    <?php endif; ?>
                    <?php if ($vector_synced_at): ?>
                        <div>Synchronisé Vector DB le <?php echo esc_html(date_i18n('d/m/Y à H:i', strtotime($vector_synced_at))); ?></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        </div>
        <?php
    }
}
