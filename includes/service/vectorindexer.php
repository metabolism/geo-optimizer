<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Vector_Indexer
{
    public const CRON_HOOK = 'geoopt_run_kb_ingestion_cron';

    private GEOOPT_Provider $provider;

    public function __construct()
    {
        $this->provider = GEOOPT::get_provider();

        // Synchronisation S3 au fil de l'eau sur le cycle de vie WordPress
        add_action('save_post', [$this, 'on_save_post'], 30, 3);
        add_action('wp_trash_post', [$this, 'on_delete_post']);
        add_action('before_delete_post', [$this, 'on_delete_post']);

        // Cron regroupé pour StartIngestionJob
        add_action(self::CRON_HOOK, [$this, 'execute_scheduled_ingestion']);

        // Endpoints AJAX pour le back-office (Outils & Metabox)
        add_action('wp_ajax_geo_opt_vector_batch', [$this, 'ajax_sync_s3_batch']);
        add_action('wp_ajax_geo_opt_start_ingestion', [$this, 'ajax_start_ingestion']);
        add_action('wp_ajax_geo_opt_ingestion_status', [$this, 'ajax_ingestion_status']);
        add_action('wp_ajax_geo_opt_vector_purge', [$this, 'ajax_purge_kb']);

        // Commandes WP-CLI : wp geoopt sync-s3 [--force] & wp geoopt ingest
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('geoopt sync-s3', [$this, 'cli_sync_s3']);
            \WP_CLI::add_command('geoopt ingest', [$this, 'cli_start_ingestion']);
        }
    }

    /**
     * AJAX : Vide tous les fichiers du stockage distant, réinitialise les metas WP
     * et lance immédiatement la synchronisation de la Knowledge Base pour vider l'index.
     */
    public function ajax_purge_kb(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Action réservée aux administrateurs.'], 403);
        }

        $next_token = sanitize_text_field(wp_unslash($_POST['next_token'] ?? ''));

        try {
            $result = $this->provider->purge_all_pages($next_token ?: null);

            // Dernier lot terminé : on nettoie les postmeta WP et on lance StartIngestionJob
            if (empty($result['next_token'])) {
                delete_post_meta_by_key('_geoopt_vector_hash');
                delete_post_meta_by_key('_geoopt_s3_key');
                delete_post_meta_by_key('_geoopt_vector_synced_at');

                $sync = $this->provider->trigger_sync();
                if (!empty($sync['started'])) {
                    update_option('geoopt_kb_dirty', 0, false);
                    update_option('geoopt_last_ingestion_job', $sync['job'], false);
                } else {
                    self::schedule_ingestion_job(120);
                }
                $result['sync'] = $sync;
            }

            wp_send_json_success($result);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * Vérifie si la page est publiée, publique et indexable (règle DSI)
     */
    public static function is_indexable(\WP_Post $post): bool
    {
        $allowed_types = GEOOPT::get_option('post_types', []);
        if (!in_array($post->post_type, $allowed_types, true)) {
            return false;
        }

        $pt_obj = get_post_type_object($post->post_type);
        if (!$pt_obj || !$pt_obj->public) {
            return false;
        }

        if ($post->post_status !== 'publish' || !empty($post->post_password)) {
            return false;
        }

        if ((int) get_post_meta($post->ID, '_yoast_wpseo_meta-robots-noindex', true) === 1) {
            return false;
        }

        return true;
    }

    /**
     * Calcule le hash de référence d'un post (contenu .txt + métadonnées JSON)
     */
    public static function compute_post_payload(\WP_Post $post): array
    {
        $built = GEOOPT_Helper::build_kb_flat_txt($post);
        $title = $built['title'];
        $txt   = $built['txt'];
        $url   = GEOOPT_Helper::normalize_prod_url(get_permalink($post));
        $lang  = GEOOPT_Helper::get_post_language($post->ID);
        $label = GEOOPT_Helper::build_s3_label($title);

        $metadata = [
            'language' => $lang,
            'url'      => $url,
            'title'    => $title,
        ];

        $hash = md5($label . '|' . wp_json_encode($metadata) . '|' . $txt);

        return [
            'label'    => $label,
            'txt'      => $txt,
            'metadata' => $metadata,
            'hash'     => $hash,
        ];
    }

    /**
     * Synchronise un post vers S3 (ou supprime ses 2 fichiers s'il n'est plus indexable).
     * Planifie automatiquement un StartIngestionJob différé si S3 a été modifié.
     */
    public function sync_post_to_s3(int $post_id, bool $force = false, bool $schedule_job = true): string
    {
        $post = get_post($post_id);
        if (!$post) {
            return 'skipped';
        }

        if (!self::is_indexable($post)) {
            $removed = $this->remove_post_from_s3($post_id, $schedule_job);
            return $removed ? 'deleted' : 'skipped';
        }

        $payload = self::compute_post_payload($post);
        if ($payload['txt'] === '') {
            return 'empty';
        }

        $s3_key = $this->provider->upsert_page(
            $post_id,
            $payload['label'],
            $payload['txt'],
            $payload['metadata']
        );

        update_post_meta($post_id, '_geoopt_s3_key', $s3_key);
        update_post_meta($post_id, '_geoopt_vector_synced_at', current_time('mysql'));

        if ($schedule_job) {
            self::schedule_ingestion_job();
        } else {
            update_option('geoopt_kb_dirty', 1, false);
        }

        return 'indexed';
    }

    /**
     * Supprime les fichiers S3 d'un post et nettoie ses metas locales
     */
    public function remove_post_from_s3(int $post_id, bool $schedule_job = true): bool
    {
        $had_sync = (bool) get_post_meta($post_id, '_geoopt_vector_synced_at', true)
            || (bool) get_post_meta($post_id, '_geoopt_s3_key', true);

        $deleted_count = 0;
        if ($had_sync) {
            try {
                $deleted_count = $this->provider->delete_page($post_id);
            } catch (\Throwable $e) {
                error_log('[GEOOPT S3 Delete Error] Post #' . $post_id . ': ' . $e->getMessage());
            }
        }

        delete_post_meta($post_id, '_geoopt_vector_hash');
        delete_post_meta($post_id, '_geoopt_s3_key');
        delete_post_meta($post_id, '_geoopt_vector_synced_at');

        if ($deleted_count > 0) {
            if ($schedule_job) {
                self::schedule_ingestion_job();
            } else {
                update_option('geoopt_kb_dirty', 1, false);
            }
            return true;
        }

        return false;
    }

    /**
     * Planifie un StartIngestionJob regroupé dans 5 minutes (évite d'appeler Bedrock à chaque sauvegarde)
     */
    public static function schedule_ingestion_job(int $delay = 300): void
    {
        update_option('geoopt_kb_dirty', 1, false);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + $delay, self::CRON_HOOK);
        }
    }

    /**
     * Exécuté par WP-Cron : lance StartIngestionJob sur Bedrock ou replanifie si un job est déjà IN_PROGRESS
     */
    public function execute_scheduled_ingestion(): void
    {
        if (!get_option('geoopt_kb_dirty')) {
            return;
        }

        try {
            $res = $this->provider->trigger_sync();

            if (!empty($res['started'])) {
                update_option('geoopt_kb_dirty', 0, false);
                update_option('geoopt_last_ingestion_job', $res['job'], false);
            } elseif (($res['reason'] ?? '') === 'already_running') {
                // Un job tourne déjà sur Bedrock : on réessaie dans 3 minutes
                wp_schedule_single_event(time() + 180, self::CRON_HOOK);
            }
        } catch (\Throwable $e) {
            error_log('[GEOOPT Bedrock StartIngestionJob Error] ' . $e->getMessage());
            wp_schedule_single_event(time() + 300, self::CRON_HOOK);
        }
    }

    public function on_save_post(int $post_id, \WP_Post $post, bool $update): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!GEOOPT::is_enabled() || empty(GEOOPT::get_option('s3_bucket'))) return;

        $allowed_types = GEOOPT::get_option('post_types', []);
        if (!in_array($post->post_type, $allowed_types, true)) return;

        try {
            $this->sync_post_to_s3($post_id, false, true);
        } catch (\Throwable $e) {
            error_log('[GEOOPT S3 Sync Error] Post #' . $post_id . ': ' . $e->getMessage());
        }
    }

    public function on_delete_post(int $post_id): void
    {
        if (!GEOOPT::is_enabled() || empty(GEOOPT::get_option('s3_bucket'))) return;
        $this->remove_post_from_s3($post_id, true);
    }

    /**
     * AJAX : Dépose un lot de pages sur S3 (sans lancer le job entre chaque lot ! Le job est planifié à la fin)
     */
    public function ajax_sync_s3_batch(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('edit_others_posts')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        $ids     = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
        $force   = !empty($_POST['force']);
        $is_last = !empty($_POST['is_last']);

        $stats = ['indexed' => 0, 'unchanged' => 0, 'deleted' => 0, 'skipped' => 0, 'errors' => []];

        foreach ($ids as $id) {
            try {
                $status = $this->sync_post_to_s3($id, $force, false);
                if (isset($stats[$status])) {
                    $stats[$status]++;
                } else {
                    $stats['skipped']++;
                }
            } catch (\Throwable $e) {
                $stats['errors'][] = "Post #{$id}: " . $e->getMessage();
            }
        }

        // Au dernier lot, si au moins un fichier S3 a été modifié, on planifie/déclenche la synchro KB
        if ($is_last && get_option('geoopt_kb_dirty')) {
            self::schedule_ingestion_job(60);
        }

        wp_send_json_success($stats);
    }

    /**
     * AJAX : Lance immédiatement StartIngestionJob (si aucun job n'est IN_PROGRESS)
     */
    public function ajax_start_ingestion(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('edit_others_posts')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        try {
            $res = $this->provider->trigger_sync();
            if (!empty($res['started'])) {
                update_option('geoopt_kb_dirty', 0, false);
                update_option('geoopt_last_ingestion_job', $res['job'], false);
            }
            wp_send_json_success($res);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * AJAX : Récupère le statut en direct du dernier job Bedrock + compteur de documents indexés
     */
    public function ajax_ingestion_status(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('edit_others_posts')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        try {
            $job       = $this->provider->get_sync_status();
            $with_docs = !empty($_POST['count_docs']);
            $doc_count = $with_docs ? $this->provider->count_indexed_documents() : null;

            if ($job) {
                update_option('geoopt_last_ingestion_job', $job, false);
            }

            wp_send_json_success([
                'job'       => $job,
                'kb_dirty'  => (bool) get_option('geoopt_kb_dirty'),
                'next_cron' => wp_next_scheduled(self::CRON_HOOK) ?: null,
                'doc_count' => $doc_count,
            ]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }
    }

    public function cli_sync_s3($args, $assoc_args): void
    {
        $force = isset($assoc_args['force']);
        $types = GEOOPT::get_option('post_types', []);

        $ids = get_posts([
            'post_type'      => $types,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        $progress = \WP_CLI\Utils\make_progress_bar('Envoi S3 pages/', count($ids));
        $changed  = 0;

        foreach ($ids as $id) {
            try {
                $res = $this->sync_post_to_s3((int) $id, $force, false);
                if ($res === 'indexed') $changed++;
            } catch (\Throwable $e) {
                \WP_CLI::warning("Erreur Post #{$id} : " . $e->getMessage());
            }
            $progress->tick();
        }

        $progress->finish();
        if ($changed > 0) {
            self::schedule_ingestion_job(30);
        }
        \WP_CLI::success("{$changed} pages mises à jour sur S3.");
    }

    public function cli_start_ingestion(): void
    {
        $res = $this->provider->trigger_sync();
        if (!empty($res['started'])) {
            update_option('geoopt_kb_dirty', 0, false);
            \WP_CLI::success('Ingestion Job démarré : ' . ($res['job']['id'] ?? ''));
        } else {
            \WP_CLI::warning('Un Ingestion Job est déjà en cours (' . ($res['job']['status'] ?? '') . ').');
        }
    }
}

new GEOOPT_Vector_Indexer();
