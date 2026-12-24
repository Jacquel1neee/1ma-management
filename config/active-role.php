<?php

return [

    'session_key' => '1ma.active_role',

    'roles' => [

        'developer' => [
            'label' => 'Developer',
            'label_zh' => '开发者',
            'rank' => 400,
            'portal' => 'admin',
            'icon' => 'code',
        ],

        'owner' => [
            'label' => 'Owner',
            'label_zh' => '老板',
            'rank' => 300,
            'portal' => 'admin',
            'icon' => 'shield',
        ],

        'admin' => [
            'label' => 'Admin',
            'label_zh' => '管理员',
            'rank' => 200,
            'portal' => 'admin',
            'icon' => 'settings',
        ],

        'coach' => [
            'label' => 'Coach',
            'label_zh' => '教练',
            'rank' => 100,
            'portal' => 'admin',
            'icon' => 'coach',
        ],

        'parent' => [
            'label' => 'Parent',
            'label_zh' => '家长',
            'rank' => 0,
            'portal' => 'member',
            'icon' => 'users',
        ],

        'student' => [
            'label' => 'Student',
            'label_zh' => '学生',
            'rank' => 0,
            'portal' => 'member',
            'icon' => 'award',
        ],

        'customer' => [
            'label' => 'Customer',
            'label_zh' => '顾客',
            'rank' => 0,
            'portal' => 'member',
            'icon' => 'store',
        ],

    ],

    'staff_roles' => [
        'developer',
        'owner',
        'admin',
        'coach',
    ],

    'management_roles' => [
        'developer',
        'owner',
        'admin',
    ],

    'member_roles' => [
        'parent',
        'student',
        'customer',
    ],

    'require_password_on_elevation' => true,

];
