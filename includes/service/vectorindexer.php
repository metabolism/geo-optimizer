<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Vector_Indexer
{
    private GEOOPT_Provider $provider;

    public function __construct()
    {
        $this->provider = new GEOOPT_AWS_Provider();

        // Hooks temps réel sur le cycle de vie des posts
        add_action('save_post', [$this, 'on_save_post'], 30, 3);
        add_action('wp_trash_post', [$this, 'on_delete_post']);
        add_action('before_delete_post', [$this, 'on_delete_post']);

        // Endpoints AJAX pour le Tool d'initialisation par batch
        add_action('wp_ajax_geo_opt_vector_batch', [$this, 'ajax_index_batch']);
        add_action('wp_ajax_geo_opt_vector_reset', [$this, 'ajax_reset_post_type']);

        // Commande WP-CLI : wp geoopt index
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('geoopt index', [$this, 'cli_index_all']);
        }
    }

    /**
     * Identifiant unique du document dans la Vector DB (compatible multisite)
     */
    public static function get_doc_id(int $post_id): string
    {
        return sprintf('blog_%d_post_%d', get_current_blog_id(), $post_id);
    }

    /**
     * Vérifie si le post doit être présent dans la Vector DB
     */
    public static function is_indexable(\WP_Post $post): bool
    {
        $allowed_types = GEOOPT::get_option('post_types', []);
        if (!in_array($post->post_type, $allowed_types, true)) {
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
     * Génère le Markdown propre d'un WP_Post (en excluant les blocs IA non validés)
     */
    public static function build_post_markdown(\WP_Post $post): string
    {
        if (empty($post->post_content)) {
            return '';
        }

        $eval          = GEOOPT_Helper::get_geo_evaluation($post->ID);
        $needs_review  = !empty($eval['needs_review']);
        $summary_block = GEOOPT::get_option('summary_block_name', '');
        $faq_block     = GEOOPT::get_option('faq_block_name', '');

        $blocks = parse_blocks($post->post_content);
        $html   = '';

        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            // Si les blocs IA sont en attente de validation, on ne les indexe pas dans la Vector DB
            if ($needs_review && $name && in_array($name, [$summary_block, $faq_block], true)) {
                continue;
            }
            $html .= render_block($block);
        }

        return GEOOPT_Helper::to_markdown($html);
    }

    /**
     * Indexe ou supprime un post dans la Vector DB
     */
    public function sync_post(int $post_id, bool $force = false): string
    {
        $post = get_post($post_id);
        if (!$post) {
            return 'skipped';
        }

        // Si le post est dépublié, protégé ou passé en noindex -> on le retire de la Vector DB
        if (!self::is_indexable($post)) {
            $this->remove_post($post_id);
            return 'deleted';
        }

        $markdown = self::build_post_markdown($post);
        if ($markdown === '') {
            $this->remove_post($post_id);
            return 'empty';
        }

        // Évite un appel API inutile au save_post si le Markdown + titre + URL n'ont pas bougé
        $url          = get_permalink($post);
        $title        = html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lang         = substr(get_locale(), 0, 2) ?: 'fr';
        $content_hash = md5($title . '|' . $url . '|' . $markdown);

        if (!$force && get_post_meta($post_id, '_geoopt_vector_hash', true) === $content_hash) {
            return 'unchanged';
        }

        $full_document = "# {$title}\nURL: {$url}\n\n{$markdown}";

        $this->provider->upsert_document(
            self::get_doc_id($post_id),
            $full_document,
            [
                'url'       => $url,
                'title'     => $title,
                'language'  => $lang,
                'post_type' => $post->post_type,
                'post_id'   => (string) $post_id,
            ]
        );

        update_post_meta($post_id, '_geoopt_vector_hash', $content_hash);
        update_post_meta($post_id, '_geoopt_vector_synced_at', current_time('mysql'));

        return 'indexed';
    }

    /**
     * Retire un post de la Vector DB et nettoie ses metas
     */
    public function remove_post(int $post_id): void
    {
        if (get_post_meta($post_id, '_geoopt_vector_synced_at', true)) {
            try {
                $this->provider->delete_document(self::get_doc_id($post_id));
            } catch (\Throwable $e) {
                error_log('[GEOOPT Vector Delete Error] Post #' . $post_id . ': ' . $e->getMessage());
            }
            delete_post_meta($post_id, '_geoopt_vector_hash');
            delete_post_meta($post_id, '_geoopt_vector_synced_at');
        }
    }

    /**
     * Hook save_post
     */
    public function on_save_post(int $post_id, \WP_Post $post, bool $update): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!GEOOPT::is_enabled() || empty(GEOOPT::get_option('ds_id'))) return;

        $allowed_types = GEOOPT::get_option('post_types', []);
        if (!in_array($post->post_type, $allowed_types, true)) return;

        try {
            $this->sync_post($post_id, false);
        } catch (\Throwable $e) {
            error_log('[GEOOPT Vector Sync Error] Post #' . $post_id . ': ' . $e->getMessage());
        }
    }

    /**
     * Hook corbeille / suppression
     */
    public function on_delete_post(int $post_id): void
    {
        if (!GEOOPT::is_enabled() || empty(GEOOPT::get_option('ds_id'))) return;
        $this->remove_post($post_id);
    }

    /**
     * AJAX : Indexe un lot d'IDs envoyé par la page Outils
     */
    public function ajax_index_batch(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('edit_others_posts')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        $ids   = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
        $force = !empty($_POST['force']);

        $stats  = ['indexed' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => []];

        foreach ($ids as $id) {
            try {
                $status = $this->sync_post($id, $force);
                if (isset($stats[$status])) {
                    $stats[$status]++;
                } else {
                    $stats['skipped']++;
                }
            } catch (\Throwable $e) {
                $stats['errors'][] = "Post #{$id}: " . $e->getMessage();
            }
        }

        wp_send_json_success($stats);
    }

    /**
     * AJAX : Réinitialise les marqueurs de synchro d'un post_type pour forcer une ré-indexation
     */
    public function ajax_reset_post_type(): void
    {
        check_ajax_referer('geo-opt', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission refusée.'], 403);
        }

        $post_type = sanitize_key($_POST['post_type'] ?? '');
        $ids = get_posts([
            'post_type'      => $post_type,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        foreach ($ids as $id) {
            $this->remove_post((int) $id);
        }

        wp_send_json_success(['cleared' => count($ids)]);
    }

    /**
     * WP-CLI : wp geoopt index [--force]
     */
    public function cli_index_all($args, $assoc_args): void
    {
        $force = isset($assoc_args['force']);
        $types = GEOOPT::get_option('post_types', []);

        if (empty($types)) {
            \WP_CLI::warning('Aucun post_type configuré dans Geo Optimizer.');
            return;
        }

        $ids = get_posts([
            'post_type'      => $types,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        $progress = \WP_CLI\Utils\make_progress_bar('Indexation Vector DB', count($ids));
        $indexed  = 0;

        foreach ($ids as $id) {
            try {
                $res = $this->sync_post((int) $id, $force);
                if ($res === 'indexed') $indexed++;
                usleep(100000); // 100ms anti-throttling AWS
            } catch (\Throwable $e) {
                \WP_CLI::warning("Erreur Post #{$id} : " . $e->getMessage());
            }
            $progress->tick();
        }

        $progress->finish();
        \WP_CLI::success("{$indexed} contenus poussés dans la Vector DB.");
    }
}

new GEOOPT_Vector_Indexer();
