<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Support;

final class EvaluationCalculator
{
    public const DEFAULT_DURATION_SECONDS = 15.0;

    public static function defaults(): array
    {
        return [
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
        ];
    }

    public static function normalize(array $rawEvaluation): array
    {
        $eval          = array_merge(self::defaults(), $rawEvaluation);
        $eval['score'] = self::computeScore($eval);

        return $eval;
    }

    public static function computeScore(array $eval): float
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
     * @return string[]
     */
    public static function getIssues(array $eval): array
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

    public static function getColorCode(float|int $score): string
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

    /**
     * @param array<int, float|int|string> $durations
     * @return float[]
     */
    public static function appendDuration(array $durations, float $seconds, int $windowSize = 20): array
    {
        $normalized   = array_values(array_map('floatval', $durations));
        $normalized[] = max(0.5, round($seconds, 2));

        if (count($normalized) > $windowSize) {
            return array_slice($normalized, -$windowSize);
        }

        return $normalized;
    }

    /**
     * @param array<int, float|int|string> $durations
     */
    public static function computeAverageDuration(array $durations, float $default = self::DEFAULT_DURATION_SECONDS): float
    {
        if (empty($durations)) {
            return $default;
        }

        $valid = array_filter(array_map('floatval', $durations), static fn (float $v): bool => $v > 0.0);
        if (empty($valid)) {
            return $default;
        }

        return round(array_sum($valid) / count($valid), 1);
    }
}
