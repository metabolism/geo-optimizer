<?php

namespace GeoOptimizer;

use GeoOptimizer\Service\TokenTracker;
use GeoOptimizer\Service\VectorIndexer;

if (!defined('ABSPATH')) {
    exit;
}

class Tools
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
        $post_types = VectorIndexer::get_indexable_post_types();
        $kb_id      = Plugin::get_option('kb_id', '');
        $ds_id      = Plugin::get_option('ds_id', '');
        $bucket      = Plugin::get_option('s3_bucket', '');
        $configured  = !empty($kb_id) && !empty($ds_id) && !empty($bucket);
        $s3_ns_label = (function_exists('is_multisite') && is_multisite())
            ? 'pages/b' . max(1, (int) get_current_blog_id()) . '-*'
            : 'pages/';

        $last_job    = get_option('geoopt_last_ingestion_job', null);
        $kb_dirty    = (bool) get_option('geoopt_kb_dirty', false);
        $next_cron   = wp_next_scheduled(VectorIndexer::CRON_HOOK);
        $usage_stats = TokenTracker::get_stats();
        $usage_cost  = '$' . number_format($usage_stats['estimated_cost_usd'], $usage_stats['estimated_cost_usd'] < 1 ? 3 : 2, '.', '');

        $all_indexable_ids = [];
        ?>
        <div class="wrap geo-settings-wrap">

            <!-- En-tête compact avec badge Budget à droite -->
            <div class="geo-header">
                <div>
                    <h1 class="geo-tools-title">Vector DB &amp; Knowledge Base</h1>
                    <p class="geo-subtitle geo-subtitle--sm">
                        Bucket <code><?= esc_html($bucket ?: '—') ?>/<?= esc_html($s3_ns_label) ?></code> · KB <code><?= esc_html($kb_id ?: '—') ?></code> · Source <code><?= esc_html($ds_id ?: '—') ?></code>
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
                <div class="geo-card-header geo-card-header--flex">
                    <div>
                        <h2>🔄 État de l'index Bedrock</h2>
                        <div id="geo-job-details" class="geo-job-meta">
                            <?php if ($last_job):
                                $failed_count = (int) ($last_job['failed'] ?? 0);
                                $status_class = $failed_count > 0 ? 'geo-text-danger' : 'geo-text-success';
                                ?>
                                Job <code><?= esc_html($last_job['id']) ?></code> :
                                <strong><?= esc_html($last_job['status']) ?></strong> —
                                <?= (int) $last_job['scanned'] ?> scannés,
                                +<?= (int) $last_job['indexed_new'] ?> ajoutés,
                                <?= (int) $last_job['deleted'] ?> supprimés,
                                <strong class="<?= esc_attr($status_class) ?>">
                                    <?= $failed_count ?> échec
                                </strong>
                            <?php else: ?>
                                <em>Cliquez sur « Actualiser » pour lire l'état AWS.</em>
                            <?php endif; ?>
                        </div>
                        <div id="geo-kb-doc-counter" class="geo-job-counter"></div>
                        <?php if ($kb_dirty): ?>
                            <div class="geo-job-pending">
                                ⏳ Modifications S3 en attente d'indexation <?= $next_cron ? '(synchro auto dans ' . esc_html(human_time_diff(time(), $next_cron)) . ')' : '' ?>.
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="geo-btn-group">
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
                        <p>Aucun type de publication sélectionné. Cochez les contenus à indexer dans <a href="<?= esc_url(admin_url('options-general.php?page=geo-optimizer-options')) ?>">Réglages → Geo optimizer</a>.</p>
                    <?php else: ?>
                        <table class="widefat striped geo-tools-table">
                            <thead>
                            <tr>
                                <th>Contenu WordPress</th>
                                <th>Indexables</th>
                                <th>Envoyées sur S3</th>
                                <th class="geo-col-right">Action</th>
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
                                $is_complete = ($synced === $total && $total > 0);
                                ?>
                                <tr>
                                    <td><strong><?= esc_html($pt_obj->labels->name) ?></strong></td>
                                    <td><?= (int) $total ?></td>
                                    <td>
                                        <span class="geo-sync-ratio <?= $is_complete ? 'is-complete' : '' ?>">
                                            <?= (int) $synced ?> / <?= (int) $total ?>
                                        </span>
                                    </td>
                                    <td class="geo-col-right">
                                        <?php if (!empty($missing_ids)): ?>
                                            <button type="button"
                                                    class="button button-primary js-geo-vector-sync"
                                                    data-ids="<?= esc_attr(wp_json_encode($missing_ids)) ?>"
                                                    data-force="0"
                                                    <?= !$configured ? 'disabled' : '' ?>>
                                                Envoyer les manquantes (<?= count($missing_ids) ?>)
                                            </button>
                                        <?php elseif ($total > 0): ?>
                                            <span class="geo-status-ok">✓ À jour</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>

                    <?php endif; ?>

                    <!-- Barre de progression (affichée uniquement pendant une opération) -->
                    <div id="geo-vector-progress-box" class="geo-progress-box">
                        <div class="geo-progress-header">
                            <strong id="geo-vector-progress-label">Opération en cours...</strong>
                            <span id="geo-vector-progress-counter">0 / 0</span>
                        </div>
                        <div class="geo-progress-track">
                            <div id="geo-vector-progress-bar" class="geo-progress-bar"></div>
                        </div>
                        <div id="geo-vector-progress-errors" class="geo-progress-errors"></div>
                    </div>

                    <!-- Accordéon discret : Maintenance avancée & Purge complète (toujours accessible même si aucun post_type n'est coché) -->
                    <details class="geo-advanced-prompt geo-tools-advanced">
                        <summary>Options avancées &amp; remise à zéro</summary>
                        <div class="geo-tools-advanced-box">
                            <div class="geo-tools-advanced-desc">
                                Ré-exporter tous les fichiers sur S3 ou purger les documents S3 de ce site (<code><?= esc_html($s3_ns_label) ?></code>) ou de tout le bucket (<code>pages/*</code>).
                            </div>
                            <div class="geo-btn-group">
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
                                    <?php if (function_exists('is_multisite') && is_multisite()): ?>
                                        <button type="button"
                                                class="button geo-btn-danger js-geo-vector-purge"
                                                data-scope="site"
                                                <?= !$configured ? 'disabled' : '' ?>>
                                            Vider ce sous-site
                                        </button>
                                        <?php if (current_user_can('manage_network')): ?>
                                            <button type="button"
                                                    id="btn-geo-vector-purge"
                                                    class="button geo-btn-danger js-geo-vector-purge"
                                                    data-scope="all"
                                                    <?= !$configured ? 'disabled' : '' ?>>
                                                Vider toute la Knowledge Base
                                            </button>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <button type="button"
                                                id="btn-geo-vector-purge"
                                                class="button geo-btn-danger js-geo-vector-purge"
                                                data-scope="all"
                                                <?= !$configured ? 'disabled' : '' ?>>
                                            Vider la Knowledge Base
                                        </button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </details>
                </div>
            </div>
        </div>
        <?php
    }
}
