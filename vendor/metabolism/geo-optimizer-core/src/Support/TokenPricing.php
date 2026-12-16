<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Support;

/**
 * Grille tarifaire multi-providers (AWS Bedrock, Azure OpenAI, OpenAI, Anthropic) en USD par million de tokens.
 */
final class TokenPricing
{
    /**
     * @return array{label: string, input: float, output: float}
     */
    public static function getModelPricing(string $modelId): array
    {
        $normalized = strtolower($modelId);

        if (str_contains($normalized, 'haiku')) {
            return ['label' => 'Claude Haiku', 'input' => 1.00, 'output' => 5.00];
        }
        if (str_contains($normalized, 'opus')) {
            return ['label' => 'Claude Opus', 'input' => 15.00, 'output' => 75.00];
        }
        if (str_contains($normalized, 'nova-lite')) {
            return ['label' => 'Amazon Nova Lite', 'input' => 0.06, 'output' => 0.24];
        }
        if (str_contains($normalized, 'nova-pro')) {
            return ['label' => 'Amazon Nova Pro', 'input' => 0.80, 'output' => 3.20];
        }
        if (str_contains($normalized, 'gpt-4o-mini') || str_contains($normalized, 'gpt-4.1-mini')) {
            return ['label' => 'GPT-4o / 4.1 Mini', 'input' => 0.40, 'output' => 1.60];
        }
        if (str_contains($normalized, 'gpt-4.1-nano')) {
            return ['label' => 'GPT-4.1 Nano', 'input' => 0.10, 'output' => 0.40];
        }
        if (str_contains($normalized, 'gpt-4o') || str_contains($normalized, 'gpt-4.1')) {
            return ['label' => 'GPT-4o / 4.1', 'input' => 2.00, 'output' => 8.00];
        }

        return ['label' => 'Claude Sonnet', 'input' => 3.00, 'output' => 15.00];
    }

    public static function calculateCallCost(int $inputTokens, int $outputTokens, string $modelId): float
    {
        $rates = self::getModelPricing($modelId);

        return (($inputTokens / 1_000_000) * $rates['input'])
             + (($outputTokens / 1_000_000) * $rates['output']);
    }

    /**
     * @return array{
     *     total_tokens: int,
     *     input_tokens: int,
     *     output_tokens: int,
     *     estimated_cost_usd: float,
     *     model_label: string
     * }
     */
    public static function consolidateStats(
        int $totalTokens,
        int $inputTokens,
        int $outputTokens,
        float $recordedCostUsd,
        string $currentModelId
    ): array {
        $pricing   = self::getModelPricing($currentModelId);
        $costUsd   = $recordedCostUsd;
        $untracked = max(0, $totalTokens - ($inputTokens + $outputTokens));

        if ($untracked > 0) {
            $estimatedIn  = (int) round($untracked * 0.85);
            $estimatedOut = $untracked - $estimatedIn;
            $costUsd     += (($estimatedIn / 1_000_000) * $pricing['input'])
                          + (($estimatedOut / 1_000_000) * $pricing['output']);
        }

        return [
            'total_tokens'       => $totalTokens,
            'input_tokens'       => $inputTokens,
            'output_tokens'      => $outputTokens,
            'estimated_cost_usd' => $costUsd,
            'model_label'        => $pricing['label'],
        ];
    }

    public static function formatCompact(int $number): string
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
