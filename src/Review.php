<?php

namespace GeoOptimizer;

use GeoOptimizer\Service\ContentExtractor;
use GeoOptimizer\Service\Evaluation;
use GeoOptimizer\Service\VectorIndexer;

if (!defined('ABSPATH')) {
    exit;
}

class Review
{
    public function __construct()
    {
        add_filter('pre_render_block', [$this, 'front_filter_unreviewed_block'], 10, 2);
        add_filter('render_block', [$this, 'admin_filter_unreviewed_block'], 1, 2);

        add_action('wp_ajax_geo_opt_validate', [$this, 'ajax_validate_handler']);
    }

    public function ajax_validate_handler(): void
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

        $geo_evaluation = Evaluation::set($post_id, [
            'needs_review' => false,
            'validated_at' => current_time('c'),
        ]);

        if (!empty(Plugin::get_option('s3_bucket'))) {
            try {
                Plugin::instance()->service(VectorIndexer::class)->sync_post_to_s3($post_id, false, true);
            } catch (\Throwable $e) {
                error_log('[GEOOPT Review Sync Error] Post #' . $post_id . ': ' . $e->getMessage());
            }
        }

        wp_send_json_success(['evaluation' => $geo_evaluation]);
    }

    public function front_filter_unreviewed_block($pre_render, $parsed_block)
    {
        if (ContentExtractor::is_rendering_export() || empty($parsed_block['blockName'])) {
            return $pre_render;
        }

        $post_id = get_the_ID();
        if (!$post_id) {
            return $pre_render;
        }

        $geo_evaluation = Evaluation::get($post_id);
        if (empty($geo_evaluation['needs_review'])) {
            return $pre_render;
        }

        if (current_user_can('edit_post', $post_id)) {
            return $pre_render;
        }

        $target_blocks = array_filter([
            Plugin::get_option('summary_block_name', ''),
            Plugin::get_option('faq_block_name', ''),
        ]);

        if (in_array($parsed_block['blockName'], $target_blocks, true)) {
            return '';
        }

        return $pre_render;
    }

    public function admin_filter_unreviewed_block($block_content, $block)
    {
        if (ContentExtractor::is_rendering_export() || empty($block_content) || empty($block['blockName'])) {
            return $block_content;
        }

        $post_id = get_the_ID();
        if (!$post_id) {
            return $block_content;
        }

        $geo_evaluation = Evaluation::get($post_id);
        if (empty($geo_evaluation['needs_review'])) {
            return $block_content;
        }

        $target_blocks = array_filter([
            Plugin::get_option('summary_block_name', ''),
            Plugin::get_option('faq_block_name', ''),
        ]);

        if (in_array($block['blockName'], $target_blocks, true)) {
            if (!current_user_can('edit_post', $post_id)) {
                return '';
            }

            // Style inline volontaire : Gutenberg rend les blocs dans une iframe éditeur où public/style.css n'est pas chargé.
            $badge = '<div class="geo-unreviewed-badge" style="display: inline-block; margin-bottom: 6px; border-radius: 4px; background: #fff3cd; border: 1px dashed #d97706; padding: 4px 10px; font-size: 11px; font-weight: 600; color: #92400e;" data-llm-ignore data-nosnippet>'
                . '⚠️ Aperçu Éditeur : Bloc en attente de relecture'
                . '</div>';

            return '<div class="geo-unreviewed-wrapper" style="position: relative; border: 1px dashed #d97706; border-radius: 6px; padding: 8px; background: rgba(255, 243, 205, 0.18);">'
                . $badge . $block_content
                . '</div>';
        }

        return $block_content;
    }
}
