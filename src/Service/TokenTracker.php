<?php

namespace GeoOptimizer\Service;

use GeoOptimizer\Core\Support\TokenPricing;
use GeoOptimizer\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

class TokenTracker
{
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

        $active_model = $model_id !== '' ? $model_id : (string) Plugin::get_option('model', '');
        $call_cost    = TokenPricing::calculateCallCost($input_tokens, $output_tokens, $active_model);

        update_option('geoopt_total_tokens', $prev_total + $total_tokens, false);
        update_option('geoopt_input_tokens', $prev_input + $input_tokens, false);
        update_option('geoopt_output_tokens', $prev_output + $output_tokens, false);
        update_option('geoopt_estimated_cost_usd', round($prev_cost + $call_cost, 6), false);
    }

    public static function get_pricing(string $model_id): array
    {
        return TokenPricing::getModelPricing($model_id);
    }

    public static function get_stats(): array
    {
        return TokenPricing::consolidateStats(
            (int) get_option('geoopt_total_tokens', 0),
            (int) get_option('geoopt_input_tokens', 0),
            (int) get_option('geoopt_output_tokens', 0),
            (float) get_option('geoopt_estimated_cost_usd', 0.0),
            (string) Plugin::get_option('model', '')
        );
    }

    public static function format_compact(int $number): string
    {
        return TokenPricing::formatCompact($number);
    }
}
