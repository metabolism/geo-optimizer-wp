<?php

namespace GeoOptimizer\Service;

use GeoOptimizer\Core\Support\EvaluationCalculator;

if (!defined('ABSPATH')) {
    exit;
}

class Evaluation
{
    public static function get($post_id): array
    {
        $raw = maybe_unserialize(get_post_meta((int) $post_id, 'geoopt_eval', true));
        return EvaluationCalculator::normalize(is_array($raw) ? $raw : []);
    }

    public static function set($post_id, array $data): array
    {
        $eval = EvaluationCalculator::normalize(array_merge(self::get($post_id), $data));
        update_post_meta((int) $post_id, 'geoopt_eval', $eval);

        return $eval;
    }

    public static function compute_score(array $eval): float
    {
        return EvaluationCalculator::computeScore($eval);
    }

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
