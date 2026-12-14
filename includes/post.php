<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Post
{
    public function __construct()
    {
        add_action('add_meta_boxes', [$this, 'add_meta_boxes']);
        add_action('wp_ajax_geo_opt_validate_exports', [$this, 'ajax_validate_exports']);
    }

    public function add_meta_boxes(): void
    {
        $viewableTypes = GEOOPT_Helper::get_viewable_post_types();
        $selectedTypes = (array) GEOOPT::get_option('post_types', []);
        $previewTypes  = array_values(array_unique(array_merge($viewableTypes, $selectedTypes)));

        if (!empty($previewTypes)) {
            add_meta_box(
                'llms_markdown_preview',
                'Aperçu Markdown IA (.md)',
                [$this, 'render_markdown_metabox'],
                $previewTypes,
                'normal',
                'low'
            );
        }

        if (!empty(GEOOPT::get_option('debug_mode')) && !empty($selectedTypes)) {
            add_meta_box(
                'geoopt_debug_prompts_preview',
                '🛠️ Debug IA — Prompts envoyés au LLM',
                [$this, 'render_debug_prompts_metabox'],
                $selectedTypes,
                'normal',
                'low'
            );
        }
    }

    public function render_markdown_metabox(\WP_Post $post): void
    {
        if ($post->post_status === 'auto-draft') {
            echo '<p><em>Enregistrez la page pour générer l’aperçu Markdown.</em></p>';
            return;
        }

        $rawHtml     = GEOOPT_Helper::get_rendered_html($post, true);
        $markdown    = GEOOPT_Helper::get_clean_markdown($post, true, true);
        $publicMdUrl = get_md_permalink($post);

        if ($rawHtml === '' && $markdown === '') {
            echo '<p><em>Ajoutez du contenu et enregistrez la page pour générer l’aperçu.</em></p>';
            return;
        }

        $mdChars   = mb_strlen($markdown);
        $mdTokens  = (int) ceil($mdChars / 4);
        $htmlChars = mb_strlen($rawHtml);

        $mdId   = 'llms-markdown-output-' . $post->ID;
        $htmlId = 'llms-rawhtml-output-' . $post->ID;
        ?>
        <div class="geo-preview-wrap">
            <!-- Barre d'actions unique -->
            <div class="geo-preview-toolbar">
                <div class="geo-preview-meta">
                    <span>
                        <strong>Markdown extrait</strong> — <?= number_format($mdChars, 0, ',', ' ') ?> car. (~<?= number_format($mdTokens, 0, ',', ' ') ?> tokens)
                    </span>
                    <?php if ($publicMdUrl && $post->post_status === 'publish'): ?>
                        <a href="<?= esc_url($publicMdUrl) ?>" target="_blank" rel="noopener" class="geo-preview-md-link">
                            Ouvrir la version <code>.md</code> ↗
                        </a>
                    <?php endif; ?>
                </div>

                <div class="geo-preview-actions">
                    <button type="button" class="button button-secondary js-geo-copy-target" data-target="<?= esc_attr($mdId) ?>" data-label="Copier le Markdown">
                        Copier le Markdown
                    </button>

                    <?php if (GEOOPT::is_enabled() && current_user_can('edit_post', $post->ID)): ?>
                        <button type="button" class="button button-primary" id="btn-geo-audit-exports" data-post-id="<?= (int) $post->ID ?>">
                            🔍 Auditer le rendu HTML / Markdown
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Résultat de l'audit IA -->
            <div id="geo-audit-exports-result" class="geo-audit-result"></div>

            <!-- Zone unique : Markdown avec liens -->
            <textarea id="<?= esc_attr($mdId) ?>" class="geo-code-textarea" readonly rows="16"><?= esc_textarea($markdown) ?></textarea>
        </div>
        <?php
    }

    /**
     * AJAX : Compare le HTML brut et le Markdown avec liens pour détecter
     * les défauts d'ordre DOM, les liens perdus (cartes <a>), les pertes éditoriales et le bruit UI.
     */
    public function ajax_validate_exports(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        $post_id = intval($_POST['post_id'] ?? 0);
        $post    = get_post($post_id);

        if (!$post || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'Autorisation refusée ou contenu introuvable.'], 403);
        }

        try {
            $raw_html = mb_substr(GEOOPT_Helper::get_rendered_html($post, true), 0, 40000);
            $markdown = mb_substr(GEOOPT_Helper::get_clean_markdown($post, true, true), 0, 25000);

            $prompt = GEOOPT_Helper::get_prompt('audit', [
                'raw_html' => $raw_html,
                'markdown' => $markdown,
            ]);

            $report = GEOOPT::get_provider()->converse($prompt, ['maxTokens' => 1500, 'temperature' => 0.0]);

            wp_send_json_success(['report' => trim((string) $report)]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    public function render_debug_prompts_metabox(\WP_Post $post): void
    {
        $debug = get_post_meta($post->ID, '_geoopt_debug_prompts', true);

        if (empty($debug) || !is_array($debug)) {
            echo '<p class="geo-debug-empty"><em>Aucun prompt capturé pour cette page. Lancez une génération avec le mode Debug actif pour enregistrer les appels envoyés au LLM.</em></p>';
            return;
        }

        $p1       = (string) ($debug['summary_prompt'] ?? '');
        $p1_out   = (string) ($debug['summary_output'] ?? '');
        $p2       = (string) ($debug['main_prompt'] ?? '');
        $p1Tokens = (int) ceil(mb_strlen($p1) / 4);
        $p2Tokens = (int) ceil(mb_strlen($p2) / 4);
        $p1Id     = 'geoopt-debug-p1-' . $post->ID;
        $p2Id     = 'geoopt-debug-p2-' . $post->ID;
        $dateStr  = !empty($debug['captured_at']) ? date_i18n('d/m/Y à H:i:s', strtotime($debug['captured_at'])) : '—';
        ?>
        <div class="geo-preview-wrap">
            <div class="geo-debug-banner">
                Dernière capture : <strong><?= esc_html($dateStr) ?></strong> ·
                Modèle : <code><?= esc_html($debug['model'] ?? '—') ?></code> ·
                Pages proches récupérées (RAG) : <strong><?= (int) ($debug['passages_count'] ?? 0) ?></strong>
            </div>

            <div class="geo-debug-grid">
                <div>
                    <div class="geo-col-header">
                        <span class="geo-col-title">
                            <strong>1. Prompt Résumé RAG (<code>summary.txt</code>)</strong> — ~<?= number_format($p1Tokens, 0, ',', ' ') ?> tok.
                        </span>
                        <button type="button" class="button button-secondary button-small js-geo-copy-target" data-target="<?= esc_attr($p1Id) ?>" data-label="Copier">
                            Copier
                        </button>
                    </div>
                    <textarea id="<?= esc_attr($p1Id) ?>" class="geo-code-textarea" readonly rows="16"><?= esc_textarea($p1) ?></textarea>

                    <?php if ($p1_out !== ''): ?>
                        <details class="geo-rag-query-details">
                            <summary>Voir la requête RAG générée (envoyée à retrieve)</summary>
                            <div class="geo-rag-query-box">
                                <?= esc_html($p1_out) ?>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>

                <div>
                    <div class="geo-col-header">
                        <span class="geo-col-title">
                            <strong>2. Prompt Principal + Contexte RAG (<code>main.txt</code>)</strong> — ~<?= number_format($p2Tokens, 0, ',', ' ') ?> tok.
                        </span>
                        <button type="button" class="button button-secondary button-small js-geo-copy-target" data-target="<?= esc_attr($p2Id) ?>" data-label="Copier">
                            Copier
                        </button>
                    </div>
                    <textarea id="<?= esc_attr($p2Id) ?>" class="geo-code-textarea" readonly rows="16"><?= esc_textarea($p2) ?></textarea>
                </div>
            </div>
        </div>
        <?php
    }
}

new GEOOPT_Post();
