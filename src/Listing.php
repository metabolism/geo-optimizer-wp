<?php

namespace GeoOptimizer;

use GeoOptimizer\Core\Support\EvaluationCalculator;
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
            $color_code = EvaluationCalculator::getColorCode($eval['score']);
            $issues     = EvaluationCalculator::getIssues($eval);
            $title      = ucfirst(implode(', ', $issues));

            echo '<a class="geo-badge geo-badge--' . esc_attr($color_code) . '" title="' . esc_attr($title) . '"></a>';
        } else {
            echo '<a class="geo-badge geo-badge--grey"></a>';
        }
    }
}
