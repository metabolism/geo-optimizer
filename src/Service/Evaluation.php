<?php

namespace GeoOptimizer\Service;

if (!defined('ABSPATH')) {
    exit;
}

class Evaluation
{
    /**
     * Retourne l'évaluation GEO consolidée d'un post WordPress.
     */
    public static function get($post_id): array
    {
        $eval = maybe_unserialize(get_post_meta($post_id, 'geoopt_eval', true));

        if (!is_array($eval)) {
            $eval = [];
        }

        $eval = array_merge([
            'has_summary'        => false,
            'has_faq'            => false,
            'is_outdated'        => false,
            'last_generated'     => false,
            'validated_at'       => '',
            'needs_review'       => false,
            'has_discrepancy'    => false,
            'discrepancy_txt'    => '',
            'choices'            => '',
            'has_seo_title'      => false,
            'has_seo_metadesc'   => false,
            'include_in_llmstxt' => false,
            'model'              => '',
            'provider'           => '',
        ], $eval);

        $eval['score'] = self::compute_score($eval);

        return $eval;
    }

    /**
     * Met à jour partiellement l'évaluation GEO d'un post.
     */
    public static function set($post_id, array $data): array
    {
        $eval = array_merge(self::get($post_id), $data);
        update_post_meta($post_id, 'geoopt_eval', $eval);

        $eval['score'] = self::compute_score($eval);

        return $eval;
    }

    /**
     * Calcule le score GEO sur 100 à partir des 7 critères d'état.
     */
    public static function compute_score(array $eval): float
    {
        $score = 0.0;
        $point = 100 / 7;

        if (!empty($eval['has_summary']))      $score += $point;
        if (!empty($eval['has_faq']))          $score += $point;
        if (empty($eval['has_discrepancy']))   $score += $point;
        if (empty($eval['is_outdated']))       $score += $point;
        if (empty($eval['needs_review']))      $score += $point;
        if (!empty($eval['has_seo_title']))    $score += $point;
        if (!empty($eval['has_seo_metadesc'])) $score += $point;

        return $score;
    }

    /**
     * Calcule l'empreinte MD5 du contenu éditorial nettoyé (hors blocs IA) pour détecter les modifications.
     */
    public static function generate_hash($post): string
    {
        return md5(ContentExtractor::get_clean_markdown($post, false, false));
    }

    public static function get_hash($post): string
    {
        return (string) get_post_meta($post->ID, '_geoopt_hash', true);
    }

    public static function update_hash($post): void
    {
        update_post_meta($post->ID, '_geoopt_hash', self::generate_hash($post));
    }
}
