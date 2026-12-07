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
        $bucket     = GEOOPT::get_option('s3_bucket', '');
        $configured = !empty($kb_id) && !empty($ds_id) && !empty($bucket);

        $last_job    = get_option('geoopt_last_ingestion_job', null);
        $kb_dirty    = (bool) get_option('geoopt_kb_dirty', false);
        $next_cron   = wp_next_scheduled(GEOOPT_Vector_Indexer::CRON_HOOK);
        $usage_stats = GEOOPT_Helper::get_token_usage_stats();
        $usage_cost  = '$' . number_format($usage_stats['estimated_cost_usd'], $usage_stats['estimated_cost_usd'] < 1 ? 3 : 2, '.', '');

        $all_indexable_ids = [];
        ?>
        <div class="wrap geo-settings-wrap">

            <!-- En-tête compact avec badge Budget à droite -->
            <div class="geo-header">
                <div>
                    <h1 style="margin-bottom:4px;">Vector DB & Knowledge Base</h1>
                    <p class="geo-subtitle" style="font-size:12px;">
                        Bucket <code><?= esc_html($bucket ?: '—') ?>/pages/</code> · KB <code><?= esc_html($kb_id ?: '—') ?></code> · Source <code><?= esc_html($ds_id ?: '—') ?></code>
                    </p>
                </div>
                <div class="geo-pill-status is-configured" title="<?= esc_attr(sprintf('Entrée : %s | Sortie : %s (%s)', number_format_i18n($usage_stats['input_tokens']), number_format_i18n($usage_stats['output_tokens']), $usage_stats['model_label'])) ?>">
                    📊 <?= esc_html(number_format_i18n($usage_stats['total_tokens'])) ?> tokens · ~<?= esc_html($usage_cost) ?>
                </div>
            </div>

            <?php if (!$configured): ?>
                <div class="notice notice-warning">
                    <p>⚠️ Renseignez le <strong>Knowledge Base ID</strong>, le <strong>Data Source ID</strong> et le <strong>Bucket S3</strong> dans <a href="<?= esc_url(admin_url('options-general.php?page=geo-optimizer-options')) ?>">Réglages → Geo optimizer</a>.</p>
                </div>
            <?php endif; ?>

            <!-- Carte unique : Statut Index + Contenus WordPress -->
            <div class="geo-card">
                <div class="geo-card-header" style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
                    <div>
                        <h2>🔄 État de l'index Bedrock</h2>
                        <div id="geo-job-details" style="font-size:12px; color:#50575e; margin-top:4px;">
                            <?php if ($last_job): ?>
                                Job <code><?= esc_html($last_job['id']) ?></code> :
                                <strong><?= esc_html($last_job['status']) ?></strong> —
                                <?= (int) $last_job['scanned'] ?> scannés,
                                +<?= (int) $last_job['indexed_new'] ?> ajoutés,
                                <?= (int) $last_job['deleted'] ?> supprimés,
                                <strong style="color:<?= ($last_job['failed'] ?? 0) > 0 ? '#d63638' : '#00a32a' ?>;">
                                    <?= (int) ($last_job['failed'] ?? 0) ?> échec
                                </strong>
                            <?php else: ?>
                                <em>Cliquez sur « Actualiser » pour lire l'état AWS.</em>
                            <?php endif; ?>
                        </div>
                        <div id="geo-kb-doc-counter" style="font-size:12px; color:#50575e; margin-top:2px;"></div>
                        <?php if ($kb_dirty): ?>
                            <div style="font-size:12px; color:#b45309; margin-top:4px;">
                                ⏳ Modifications S3 en attente d'indexation <?= $next_cron ? '(synchro auto dans ' . esc_html(human_time_diff(time(), $next_cron)) . ')' : '' ?>.
                            </div>
                        <?php endif; ?>
                    </div>

                    <div style="display:flex; gap:8px;">
                        <button type="button" class="button" id="btn-geo-refresh-job" <?= !$configured ? 'disabled' : '' ?>>
                            Actualiser
                        </button>
                        <button type="button" class="button button-secondary" id="btn-geo-trigger-ingestion" <?= !$configured ? 'disabled' : '' ?>>
                            Synchroniser l'index KB
                        </button>
                    </div>
                </div>

                <div class="geo-card-body">
                    <?php if (empty($post_types)): ?>
                        <p>Aucun type de publication sélectionné dans les réglages.</p>
                    <?php else: ?>
                        <table class="widefat striped" style="border:1px solid #e5e7eb; box-shadow:none;">
                            <thead>
                            <tr>
                                <th>Contenu WordPress</th>
                                <th>Indexables</th>
                                <th>Envoyées sur S3</th>
                                <th style="text-align:right;">Action</th>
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

                                $all_indexable_ids = array_merge($all_indexable_ids, $indexable_ids);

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
                                    <td><strong><?= esc_html($pt_obj->labels->name) ?></strong></td>
                                    <td><?= (int) $total ?></td>
                                    <td>
                                        <span style="color:<?= ($synced === $total && $total > 0) ? '#00a32a' : '#50575e' ?>; font-weight:600;">
                                            <?= (int) $synced ?> / <?= (int) $total ?>
                                        </span>
                                    </td>
                                    <td style="text-align:right;">
                                        <?php if (!empty($missing_ids)): ?>
                                            <button type="button"
                                                    class="button button-primary js-geo-vector-sync"
                                                    data-ids="<?= esc_attr(wp_json_encode($missing_ids)) ?>"
                                                    data-force="0"
                                                    <?= !$configured ? 'disabled' : '' ?>>
                                                Envoyer les manquantes (<?= count($missing_ids) ?>)
                                            </button>
                                        <?php elseif ($total > 0): ?>
                                            <span style="color:#00a32a; font-size:12px;">✓ À jour</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>

                        <!-- Barre de progression (affichée uniquement pendant une opération) -->
                        <div id="geo-vector-progress-box" style="display:none; margin-top:16px; background:#f6f7f7; border:1px solid #dcdcde; border-radius:6px; padding:14px;">
                            <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                                <strong id="geo-vector-progress-label">Opération en cours...</strong>
                                <span id="geo-vector-progress-counter">0 / 0</span>
                            </div>
                            <div style="width:100%; background:#e5e7eb; height:8px; border-radius:4px; overflow:hidden;">
                                <div id="geo-vector-progress-bar" style="width:0%; background:#2271b1; height:100%; transition:width 0.25s;"></div>
                            </div>
                            <div id="geo-vector-progress-errors" style="margin-top:8px; color:#d63638; font-size:12px;"></div>
                        </div>

                        <!-- Accordéon discret : Maintenance avancée & Purge complète -->
                        <details class="geo-advanced-prompt" style="margin-top:18px; margin-bottom:0;">
                            <summary style="color:#646970;">Options avancées &amp; remise à zéro</summary>
                            <div style="margin-top:12px; padding:12px; background:#fafafa; border:1px solid #e5e7eb; border-radius:6px; display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
                                <div style="font-size:12px; color:#50575e;">
                                    Ré-exporter tous les fichiers sur S3 ou vider complètement le dossier <code>pages/</code> (supprime aussi les anciens documents hors WordPress de la Knowledge Base).
                                </div>
                                <div style="display:flex; gap:8px;">
                                    <?php if (!empty($all_indexable_ids)): ?>
                                        <button type="button"
                                                class="button js-geo-vector-sync"
                                                data-ids="<?= esc_attr(wp_json_encode(array_values($all_indexable_ids))) ?>"
                                                data-force="1"
                                                data-confirm="1"
                                                <?= !$configured ? 'disabled' : '' ?>>
                                            Tout ré-écrire sur S3 (<?= count($all_indexable_ids) ?>)
                                        </button>
                                    <?php endif; ?>

                                    <?php if (current_user_can('manage_options')): ?>
                                        <button type="button"
                                                id="btn-geo-vector-purge"
                                                class="button"
                                                style="color:#d63638; border-color:#d63638;"
                                                <?= !$configured ? 'disabled' : '' ?>>
                                            Vider la Knowledge Base
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
    }
}

new GEOOPT_Tools();
