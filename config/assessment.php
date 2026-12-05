<?php

return [
    'monitoring_analysis_enabled' => (bool) env('TOA_MONITORING_ANALYSIS_ENABLED', false),

    'item_analysis' => [
        'minimum_responses' => (int) env('ITEM_ANALYSIS_MIN_RESPONSES', 30),
        'upper_lower_group_ratio' => (float) env('ITEM_ANALYSIS_GROUP_RATIO', 0.27),
        'distractor_minimum_rate' => (float) env('ITEM_ANALYSIS_DISTRACTOR_MIN_RATE', 0.05),
    ],

    'types' => [
        'regular' => 'Try Out Reguler',
        'together' => 'Try Out Bersama',
    ],
];
