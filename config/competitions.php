<?php

return [
    'management_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_COMPETITION_MANAGEMENT', false),

    'registration_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_COMPETITION_REGISTRATION', false),

    'results_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_COMPETITION_RESULTS', false),

    'results' => [
        'gold' => ['en' => 'Gold', 'zh' => '金牌'],
        'silver' => ['en' => 'Silver', 'zh' => '银牌'],
        'bronze' => ['en' => 'Bronze', 'zh' => '铜牌'],
        'participation' => ['en' => 'Participation', 'zh' => '参赛'],
        'withdrawn' => ['en' => 'Withdrawn', 'zh' => '退赛'],
        'absent' => ['en' => 'Absent', 'zh' => '缺席'],
        'disqualified' => ['en' => 'Disqualified', 'zh' => '取消资格'],
    ],

    'teams_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_COMPETITION_TEAMS', false),

    'team_finance_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_COMPETITION_TEAM_FINANCE', false),

    'team_fee_modes' => [
        'free' => ['en' => 'Free', 'zh' => '免费'],
        'per_player' => ['en' => 'Per player', 'zh' => '按人收费'],
        'team_split' => ['en' => 'Split team fee', 'zh' => '整队平分'],
        'team_single' => ['en' => 'Single payer', 'zh' => '整队代付'],
    ],

    'disciplines' => [
        'sparring' => [
            'en' => 'Sparring',
            'zh' => '对打',
        ],
        'pattern' => [
            'en' => 'Pattern',
            'zh' => '套路',
        ],
        'team_sparring' => [
            'en' => 'Team Sparring',
            'zh' => '团体对打',
        ],
        'team_pattern' => [
            'en' => 'Team Pattern',
            'zh' => '团体套路',
        ],
        'custom' => [
            'en' => 'Custom event',
            'zh' => '自定义项目',
        ],
    ],
];
