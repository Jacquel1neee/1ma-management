<?php

return [

    'management_enabled' => false,

    'enforcement_enabled' => false,

    'legacy_unconfigured_enabled' => true,

    'dependencies' => [
        'attendance' => ['students', 'coaching'],
        'teaching' => ['coaching'],
        'membership' => ['students'],
        'payroll' => ['coaching', 'teaching'],
        'grading' => ['students'],
        'competitions' => ['students'],
        'member_portal' => ['students'],
    ],

    'authorized_user_ids' => [],

    'catalog' => [
        'students' => [
            'en' => 'Students',
            'zh' => '学生管理',
        ],
        'coaching' => [
            'en' => 'Coaching',
            'zh' => '教练管理',
        ],
        'attendance' => [
            'en' => 'Attendance',
            'zh' => '出勤管理',
        ],
        'teaching' => [
            'en' => 'Teaching Records',
            'zh' => '教学记录',
        ],
        'membership' => [
            'en' => 'Membership',
            'zh' => '会员管理',
        ],
        'finance' => [
            'en' => 'Finance',
            'zh' => '财务管理',
        ],
        'payroll' => [
            'en' => 'Payroll',
            'zh' => '薪资管理',
        ],
        'grading' => [
            'en' => 'Grading',
            'zh' => '升带考试',
        ],
        'competitions' => [
            'en' => 'Competitions',
            'zh' => '比赛管理',
        ],
        'equipment' => [
            'en' => 'Equipment Store',
            'zh' => '装备商城',
        ],
        'member_portal' => [
            'en' => 'Parent & Student Portal',
            'zh' => '家长及学生中心',
        ],
        'website' => [
            'en' => 'Academy Website',
            'zh' => '道馆官网',
        ],
        'pwa' => [
            'en' => 'Progressive Web App',
            'zh' => '手机网页应用',
        ],
    ],

];
