<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Tools
{
    public function __construct()
    {
        add_action('admin_menu', [$this, 'admin_menu']);
    }

    public function admin_menu(): void
    {
        $capability = apply_filters('geoopt_tools_capability', 'edit_others_posts');

        add_submenu_page(
                'tools.php',
                'GEO Optimizer — Vector DB',
                'Geo optimizer',
                $capability,
                'geo-optimizer',
                [$this, 'render_tools_page']
        );
    }

    public function render_tools_page(): void
    {
        $post_types = GEOOPT::get_option('post_types', []);
        $kb_id      = GEOOPT::get_option('kb_id', '');
        $ds_id      = GEOOPT::get_option('ds_id', '');
        ?>
        <div class="wrap geo-settings-wrap">
            <div class="geo-header">
                <div class="geo-header-title">
                    <div>
                        <h1>Synchronisation Vector DB</h1>
                        <p class="geo-subtitle">Initialisez ou mettez à jour l'index vectoriel AWS Bedrock avec le Markdown propre de vos contenus publiés.</p>
                    </div>
                </div>
            </div>

            <?php if (empty($kb_id) || empty($ds_id)): ?>
                <div class="notice notice-warning">
                    <p>⚠️ Veuillez renseigner le <strong>Knowledge Base ID</strong> et le <strong>Data Source ID (Custom)</strong> dans <a href="<?= esc_url(admin_url('options-general.php?page=geo-optimizer-options')) ?>">Réglages → Geo optimizer</a> avant de lancer l'indexation.</p>
                </div>
            <?php endif; ?>

            <div class="geo-card">
                <div class="geo-card-header">
                    <h2>📚 État de l'indexation par type de contenu</h2>
                    <p>Les contenus en brouillon, protégés par mot de passe ou marqués <code>noindex</code> sont automatiquement exclus.</p>
                </div>
                <div class="geo-card-body">
                    <?php if (empty($post_types)): ?>
                        <p>Aucun type de publication sélectionné dans les réglages.</p>
                    <?php else: ?>
                        <table class="widefat striped" style="margin-bottom: 20px;">
                            <thead>
                            <tr>
                                <th>Type de contenu</th>
                                <th>Publiés (indexables)</th>
                                <th>Synchronisés Vector DB</th>
                                <th>Progression</th>
                                <th style="text-align:right;">Actions</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($post_types as $pt_slug):
                                $pt_obj = get_post_type_object($pt_slug);
                                if (!$pt_obj) continue;

                                // Tous les posts publiés hors noindex
                                $indexable_ids = get_posts([
                                        'post_type'      => $pt_slug,
                                        'post_status'    => 'publish',
                                        'posts_per_page' => -1,
                                        'fields'         => 'ids',
                                        'has_password'   => false,
                                        'meta_query'     => [
                                                'relation' => 'OR',
                                                ['key' => '_yoast_wpseo_meta-robots-noindex', 'compare' => 'NOT EXISTS'],
                                                ['key' => '_yoast_wpseo_meta-robots-noindex', 'value' => '1', 'compare' => '!='],
                                        ],
                                ]);

                                $synced_ids = [];
                                foreach ($indexable_ids as $pid) {
                                    if (get_post_meta($pid, '_geoopt_vector_synced_at', true)) {
                                        $synced_ids[] = $pid;
                                    }
                                }

                                $missing_ids = array_values(array_diff($indexable_ids, $synced_ids));
                                $total       = count($indexable_ids);
                                $synced      = count($synced_ids);
                                $pct         = $total > 0 ? round(($synced / $total) * 100) : 100;
                                ?>
                                <tr>
                                    <td><strong><?= esc_html($pt_obj->labels->name) ?></strong> <code>(<?= esc_html($pt_slug) ?>)</code></td>
                                    <td><?= (int) $total ?></td>
                                    <td><span class="geo-synced-count"><?= (int) $synced ?></span> / <?= (int) $total ?></td>
                                    <td><strong><?= (int) $pct ?> %</strong></td>
                                    <td style="text-align:right; display:flex; gap:8px; justify-content:flex-end;">
                                        <?php if (!empty($missing_ids)): ?>
                                            <button type="button"
                                                    class="button button-primary js-geo-vector-sync"
                                                    data-ids="<?= esc_attr(wp_json_encode($missing_ids)) ?>"
                                                    data-force="0"
                                                    <?= (empty($kb_id) || empty($ds_id)) ? 'disabled' : '' ?>>
                                                Indexer les manquants (<?= count($missing_ids) ?>)
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($total > 0): ?>
                                            <button type="button"
                                                    class="button button-secondary js-geo-vector-sync"
                                                    data-ids="<?= esc_attr(wp_json_encode(array_values($indexable_ids))) ?>"
                                                    data-force="1"
                                                    <?= (empty($kb_id) || empty($ds_id)) ? 'disabled' : '' ?>>
                                                Tout ré-indexer
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>

                        <!-- Barre de progression AJAX -->
                        <div id="geo-vector-progress-box" style="display:none; background:#f6f7f7; border:1px solid #dcdcde; border-radius:6px; padding:16px;">
                            <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                                <strong id="geo-vector-progress-label">Synchronisation en cours...</strong>
                                <span id="geo-vector-progress-counter">0 / 0</span>
                            </div>
                            <div style="width:100%; background:#e5e7eb; height:10px; border-radius:5px; overflow:hidden;">
                                <div id="geo-vector-progress-bar" style="width:0%; background:#2271b1; height:100%; transition:width 0.25s;"></div>
                            </div>
                            <div id="geo-vector-progress-errors" style="margin-top:10px; color:#d63638; font-size:12px;"></div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
    }
}

new GEOOPT_Tools();
