<?php

return [

    'preorders_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_EQUIPMENT_PREORDERS', false),

    'preorder_statuses' => [
        'pending_payment',
        'payment_submitted',
        'paid',
        'ordered',
        'ready_for_collection',
        'collected',
        'cancelled',
    ],

    'enquiries_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_EQUIPMENT_ENQUIRIES', false),

    'enquiry_statuses' => [
        'submitted',
        'quoted',
        'accepted',
        'declined',
        'cancelled',
    ],

    'management_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_EQUIPMENT_MANAGEMENT', false),

    'store_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_EQUIPMENT_STORE', false),

    'orders_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_EQUIPMENT_ORDERS', false),

    'finance_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_EQUIPMENT_FINANCE', false),

    'currency' => 'MYR',

    'suggested_categories' => [
        'dobok' => [
            'en' => 'Dobok',
            'zh' => '道服',
        ],
        'belt' => [
            'en' => 'Belts',
            'zh' => '腰带',
        ],
        'sparring' => [
            'en' => 'Sparring equipment',
            'zh' => '对打装备',
        ],
        'protection' => [
            'en' => 'Protective equipment',
            'zh' => '防护装备',
        ],
        'apparel' => [
            'en' => 'Academy apparel',
            'zh' => '道馆服装',
        ],
        'accessories' => [
            'en' => 'Accessories',
            'zh' => '配件',
        ],
        'other' => [
            'en' => 'Other products',
            'zh' => '其他商品',
        ],
    ],

    'product_statuses' => [
        'draft',
        'published',
        'archived',
    ],

    'movement_types' => [
        'stock_in',
        'stock_out',
        'reserve',
        'release',
        'fulfil',
        'adjustment_in',
        'adjustment_out',
    ],
];
