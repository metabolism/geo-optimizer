<?php

namespace GeoOptimizer;

use GeoOptimizer\Service\Evaluation;

if (!defined('ABSPATH')) {
    exit;
}

class Listing
{
    public function __construct()
    {
        if (!is_admin() || !Plugin::is_enabled()) {
            return;
        }

        foreach ((array) Plugin::get_option('post_types', []) as $post_type) {
            add_filter("manage_{$post_type}_posts_columns", [$this, 'manage_columns']);
            add_action("manage_{$post_type}_posts_custom_column", [$this, 'manage_posts_custom_column'], 10, 2);
        }
    }

    public function manage_columns(array $columns): array
    {
        $columns['geo-score'] = 'GEO';
        return $columns;
    }

    public function manage_posts_custom_column(string $column_name, int $item_id): void
    {
        if ($column_name !== 'geo-score') {
            return;
        }

        $eval = Evaluation::get($item_id);
        if ($eval) {
            $color_code = self::get_color_code($eval['score']);
            $issues     = self::get_issues($eval);
            $title      = ucfirst(implode(', ', $issues));

            echo '<a class="geo-badge geo-badge--' . esc_attr($color_code) . '" title="' . esc_attr($title) . '"></a>';
        } else {
            echo '<a class="geo-badge geo-badge--grey"></a>';
        }
    }

    private static function get_issues(array $eval): array
    {
        $issues = [];

        if (empty($eval['has_summary']))      $issues[] = 'bloc résumé manquant';
        if (empty($eval['has_faq']))          $issues[] = 'bloc FAQ manquant';
        if (!empty($eval['has_discrepancy'])) $issues[] = 'divergences détectées';
        if (!empty($eval['is_outdated']))     $issues[] = "n'est plus à jour";
        if (!empty($eval['needs_review']))    $issues[] = 'a besoin de relecture';
        if (empty($eval['has_seo_title']))    $issues[] = "n'a pas de titre SEO";
        if (empty($eval['has_seo_metadesc'])) $issues[] = "n'a pas de description SEO";

        return $issues;
    }

    private static function get_color_code(float|int $score): string
    {
        if (!$score) {
            return 'grey';
        }

        if (round((float) $score) >= 100) {
            return 'green';
        }

        if ($score > 50) {
            return 'orange';
        }

        return 'red';
    }
}
