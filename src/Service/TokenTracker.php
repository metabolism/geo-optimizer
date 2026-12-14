<?php

namespace GeoOptimizer\Service;

use GeoOptimizer\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

class TokenTracker
{
    /**
     * Enregistre la consommation de tokens (entrée / sortie) et calcule le coût estimé en USD ($).
     */
    public static function record(int $input_tokens, int $output_tokens, int $total_tokens = 0, string $model_id = ''): void
    {
        if ($total_tokens <= 0) {
            $total_tokens = $input_tokens + $output_tokens;
        }
        if ($total_tokens <= 0) {
            return;
        }

        $prev_total  = (int) get_option('geoopt_total_tokens', 0);
        $prev_input  = (int) get_option('geoopt_input_tokens', 0);
        $prev_output = (int) get_option('geoopt_output_tokens', 0);
        $prev_cost   = (float) get_option('geoopt_estimated_cost_usd', 0.0);

        $rates     = self::get_pricing($model_id ?: (string) Plugin::get_option('model', ''));
        $call_cost = (($input_tokens / 1_000_000) * $rates['input']) + (($output_tokens / 1_000_000) * $rates['output']);

        update_option('geoopt_total_tokens', $prev_total + $total_tokens, false);
        update_option('geoopt_input_tokens', $prev_input + $input_tokens, false);
        update_option('geoopt_output_tokens', $prev_output + $output_tokens, false);
        update_option('geoopt_estimated_cost_usd', round($prev_cost + $call_cost, 6), false);
    }

    /**
     * Retourne la grille tarifaire USD / 1M tokens selon l'identifiant du modèle.
     */
    public static function get_pricing(string $model_id): array
    {
        $m = strtolower($model_id);

        if (str_contains($m, 'haiku')) {
            return ['label' => 'Claude Haiku', 'input' => 1.00, 'output' => 5.00];
        }
        if (str_contains($m, 'opus')) {
            return ['label' => 'Claude Opus', 'input' => 15.00, 'output' => 75.00];
        }
        if (str_contains($m, 'nova-lite')) {
            return ['label' => 'Amazon Nova Lite', 'input' => 0.06, 'output' => 0.24];
        }
        if (str_contains($m, 'nova-pro')) {
            return ['label' => 'Amazon Nova Pro', 'input' => 0.80, 'output' => 3.20];
        }

        return ['label' => 'Claude Sonnet', 'input' => 3.00, 'output' => 15.00];
    }

    /**
     * Retourne les statistiques consolidées de consommation et le coût estimé en USD.
     */
    public static function get_stats(): array
    {
        $total_tokens  = (int) get_option('geoopt_total_tokens', 0);
        $input_tokens  = (int) get_option('geoopt_input_tokens', 0);
        $output_tokens = (int) get_option('geoopt_output_tokens', 0);
        $cost_usd      = (float) get_option('geoopt_estimated_cost_usd', 0.0);
        $pricing       = self::get_pricing((string) Plugin::get_option('model', ''));

        $untracked = max(0, $total_tokens - ($input_tokens + $output_tokens));
        if ($untracked > 0) {
            $est_in    = (int) round($untracked * 0.85);
            $est_out   = $untracked - $est_in;
            $cost_usd += (($est_in / 1_000_000) * $pricing['input']) + (($est_out / 1_000_000) * $pricing['output']);
        }

        return [
            'total_tokens'       => $total_tokens,
            'input_tokens'       => $input_tokens,
            'output_tokens'      => $output_tokens,
            'estimated_cost_usd' => $cost_usd,
            'model_label'        => $pricing['label'],
        ];
    }

    /**
     * Formate un volume de tokens en notation compacte (ex: 14.2k, 1.25M).
     */
    public static function format_compact(int $number): string
    {
        if ($number >= 1_000_000) {
            return number_format($number / 1_000_000, 2, '.', '') . 'M';
        }
        if ($number >= 1_000) {
            return number_format($number / 1_000, 1, '.', '') . 'k';
        }
        return (string) $number;
    }
}
