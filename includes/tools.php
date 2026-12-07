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
                'GEO Optimizer — S3 & Knowledge Base',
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
        $bucket     = GEOOPT::get_option('s3_bucket', '');
        $configured = !empty($kb_id) && !empty($ds_id) && !empty($bucket);

        $last_job   = get_option('geoopt_last_ingestion_job', null);
        $kb_dirty   = (bool) get_option('geoopt_kb_dirty', false);
        $next_cron  = wp_next_scheduled(GEOOPT_Vector_Indexer::CRON_HOOK);
        ?>
        <div class="wrap geo-settings-wrap">
            <div class="geo-header">
                <div class="geo-header-title">
                    <div>
                        <h1>Synchronisation S3 & Knowledge Base Bedrock</h1>
                        <p class="geo-subtitle">Bucket : <code><?= esc_html($bucket ?: 'Non configuré') ?>/pages/</code> — KB : <code><?= esc_html($kb_id ?: '—') ?></code> — Data Source : <code><?= esc_html($ds_id ?: '—') ?></code></p>
                    </div>
                </div>
            </div>

            <?php if (!$configured): ?>
                <div class="notice notice-warning">
                    <p>⚠️ Veuillez renseigner le <strong>Knowledge Base ID</strong>, le <strong>Data Source ID</strong> et le <strong>Bucket S3</strong> dans <a href="<?= esc_url(admin_url('options-general.php?page=geo-optimizer-options')) ?>">Réglages → Geo optimizer</a>.</p>
                </div>
            <?php endif; ?>

            <?php
            $usage_stats = GEOOPT_Helper::get_token_usage_stats();
            $usage_cost  = '$' . number_format($usage_stats['estimated_cost_usd'], $usage_stats['estimated_cost_usd'] < 1 ? 3 : 2, '.', '');
            ?>
            <!-- Carte 0 : Consommation Tokens & Budget -->
            <div class="geo-card" style="margin-bottom: 20px;">
                <div class="geo-card-header">
                    <h2>📊 Consommation IA & Budget estimé</h2>
                    <p>Suivi cumulé des tokens consommés lors des générations éditoriales (résumés, FAQ, analyses RAG).</p>
                </div>
                <div class="geo-card-body" style="display:flex; gap:24px; flex-wrap:wrap;">
                    <div>
                        <span style="display:block; font-size:11px; color:#646970; text-transform:uppercase;">Tokens totaux</span>
                        <strong style="font-size:20px; color:#1d2327;"><?= esc_html(number_format_i18n($usage_stats['total_tokens'])) ?></strong>
                    </div>
                    <div>
                        <span style="display:block; font-size:11px; color:#646970; text-transform:uppercase;">Entrée / Sortie</span>
                        <strong style="font-size:16px; color:#1d2327;"><?= esc_html(number_format_i18n($usage_stats['input_tokens'])) ?> / <?= esc_html(number_format_i18n($usage_stats['output_tokens'])) ?></strong>
                    </div>
                    <div>
                        <span style="display:block; font-size:11px; color:#646970; text-transform:uppercase;">Budget estimé (<?= esc_html($usage_stats['model_label']) ?>)</span>
                        <strong style="font-size:20px; color:#2271b1;"><?= esc_html($usage_cost) ?> USD</strong>
                    </div>
                </div>
            </div>

            <!-- Carte 1 : Statut du Job d'ingestion Bedrock -->
            <div class="geo-card" style="margin-bottom: 20px;">
                <div class="geo-card-header" style="display:flex; justify-content:space-between; align-items:center;">
                    <div>
                        <h2>🔄 Synchronisation Bedrock (StartIngestionJob)</h2>
                        <p>Regroupe les mises à jour déposées sur S3 vers l'index vectoriel Cohere Embed v4.</p>
                    </div>
                    <div style="display:flex; gap:8px;">
                        <button type="button" class="button button-secondary" id="btn-geo-refresh-job" <?= !$configured ? 'disabled' : '' ?>>
                            Actualiser l'état AWS
                        </button>
                        <button type="button" class="button button-primary" id="btn-geo-trigger-ingestion" <?= !$configured ? 'disabled' : '' ?>>
                            Lancer la synchro KB maintenant
                        </button>
                    </div>
                </div>
                <div class="geo-card-body">
                    <div id="geo-ingestion-status-panel" style="background:#f6f7f7; border:1px solid #dcdcde; border-radius:6px; padding:14px;">
                        <?php if ($kb_dirty): ?>
                            <p style="margin:0 0 8px; color:#92400e; font-weight:600;">
                                ⏳ Des modifications S3 sont en attente d'indexation Bedrock
                                <?= $next_cron ? '(prochain cron prévu dans ' . esc_html(human_time_diff(time(), $next_cron)) . ')' : '' ?>.
                            </p>
                        <?php endif; ?>

                        <div id="geo-job-details">
                            <?php if ($last_job): ?>
                                <strong>Dernier Job connu (<code><?= esc_html($last_job['id']) ?></code>) :</strong>
                                Statut <code><?= esc_html($last_job['status']) ?></code> —
                                Scannés : <?= (int) $last_job['scanned'] ?> |
                                Nouveaux : <?= (int) $last_job['indexed_new'] ?> |
                                Modifiés : <?= (int) $last_job['indexed_modified'] ?> |
                                Supprimés : <?= (int) $last_job['deleted'] ?> |
                                <strong style="color:<?= ($last_job['failed'] ?? 0) > 0 ? '#d63638' : '#1d2327' ?>;">
                                    En échec : <?= (int) ($last_job['failed'] ?? 0) ?>
                                </strong>
                            <?php else: ?>
                                <em>Cliquez sur « Actualiser l'état AWS » pour interroger le dernier job d'ingestion Bedrock et le nombre de documents indexés.</em>
                            <?php endif; ?>
                        </div>
                        <div id="geo-kb-doc-counter" style="margin-top:8px; font-size:12px; color:#50575e;"></div>
                    </div>
                </div>
            </div>

            <!-- Carte 2 : Fichiers S3 par type de contenu -->
            <div class="geo-card">
                <div class="geo-card-header">
                    <h2>📦 Dépôt S3 (<code>pages/&lt;idWP&gt;-&lt;libellé&gt;.txt</code>)</h2>
                    <p>Seules les pages publiées, publiques et non marquées <code>noindex</code> sont exportées. Évitez de forcer la ré-écriture complète sans nécessité (quota Cohere Embed v4 : ~150k tokens/min).</p>
                </div>
                <div class="geo-card-body">
                    <?php if (empty($post_types)): ?>
                        <p>Aucun type de publication sélectionné dans les réglages.</p>
                    <?php else: ?>
                        <table class="widefat striped" style="margin-bottom: 20px;">
                            <thead>
                            <tr>
                                <th>Type de contenu</th>
                                <th>Pages publiées (indexables)</th>
                                <th>Déposées sur S3 (suivies par WP)</th>
                                <th style="text-align:right;">Actions S3</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($post_types as $pt_slug):
                                $pt_obj = get_post_type_object($pt_slug);
                                if (!$pt_obj) continue;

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
                                ?>
                                <tr>
                                    <td><strong><?= esc_html($pt_obj->labels->name) ?></strong> <code>(<?= esc_html($pt_slug) ?>)</code></td>
                                    <td><?= (int) $total ?></td>
                                    <td><?= (int) $synced ?> / <?= (int) $total ?></td>
                                    <td style="text-align:right; display:flex; gap:8px; justify-content:flex-end;">
                                        <?php if (!empty($missing_ids)): ?>
                                            <button type="button"
                                                    class="button button-primary js-geo-vector-sync"
                                                    data-ids="<?= esc_attr(wp_json_encode($missing_ids)) ?>"
                                                    data-force="0"
                                                    <?= !$configured ? 'disabled' : '' ?>>
                                                Envoyer les nouvelles pages (<?= count($missing_ids) ?>)
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($total > 0): ?>
                                            <button type="button"
                                                    class="button button-secondary js-geo-vector-sync"
                                                    data-ids="<?= esc_attr(wp_json_encode(array_values($indexable_ids))) ?>"
                                                    data-force="0"
                                                    <?= !$configured ? 'disabled' : '' ?>>
                                                Vérifier & pousser les modifiées
                                            </button>
                                            <button type="button"
                                                    class="button js-geo-vector-sync"
                                                    data-ids="<?= esc_attr(wp_json_encode(array_values($indexable_ids))) ?>"
                                                    data-force="1"
                                                    data-confirm="1"
                                                    <?= !$configured ? 'disabled' : '' ?>>
                                                Tout ré-écrire sur S3
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>

                        <div id="geo-vector-progress-box" style="display:none; background:#f6f7f7; border:1px solid #dcdcde; border-radius:6px; padding:16px;">
                            <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                                <strong id="geo-vector-progress-label">Envoi vers S3 en cours...</strong>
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
