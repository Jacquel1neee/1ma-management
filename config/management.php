<?php

return [

    'navigation' => [

        [
            'label' => 'Dashboard',
            'zh' => '管理首页',
            'icon' => 'dashboard',
            'permission' => 'dashboard.view',
            'route' => 'admin.dashboard',
        ],

        [
            'label' => 'Students',
            'zh' => '学生管理',
            'icon' => 'users',
            'permission' => 'students.view',
            'route' => 'admin.students.index',
        ],

        [
            'label' => 'Coaches',
            'zh' => '教练管理',
            'icon' => 'coach',
            'permission' => 'coaches.view',
            'route' => 'admin.coaches.index',
        ],

        [
            'label' => 'Attendance',
            'zh' => '出席记录',
            'icon' => 'attendance',
            'permission' => 'attendance.view',
            'route' => 'admin.attendance.index',
        ],

        [
            'label' => 'Teaching Records',
            'zh' => '教学记录',
            'icon' => 'clipboard',
            'permission' => 'teaching.view-own',
            'route' => 'admin.teaching.index',
        ],

        [
            'label' => 'Membership',
            'zh' => '会员管理',
            'icon' => 'card',
            'permission' => 'memberships.view',
            'route' => 'admin.memberships.index',
        ],

        [
            'label' => 'Payments',
            'zh' => '付款管理',
            'icon' => 'wallet',
            'permission' => 'payments.view',
            'route' => 'admin.payments.index',
        ],

        [
            'label' => 'Payroll',
            'zh' => '薪资管理',
            'icon' => 'wallet',
            'permission' => 'payroll.view-own',
            'route' => 'admin.payroll.index',
        ],

        [
            'label' => 'Grading',
            'zh' => '考试管理',
            'icon' => 'award',
            'permission' => 'grading.view',
            'route' => 'admin.grading.index',
        ],

        [
            'label' => 'Competitions',
            'zh' => '比赛管理',
            'icon' => 'trophy',
            'permission' => 'competitions.view',
            'route' => 'admin.competitions.index',
        ],

        [
            'label' => 'Store',
            'zh' => '装备商城',
            'icon' => 'store',
            'permission' => 'store.manage-products',
            'route' => 'admin.store.index',
        ],

        [
            'label' => 'Notifications',
            'zh' => '通知中心',
            'icon' => 'bell',
            'permission' => 'notifications.view',
            'route' => 'admin.notifications.index',
        ],

        [
            'label' => 'Staff & Access',
            'zh' => '员工与权限',
            'icon' => 'shield',
            'permission' => 'staff.view',
            'route' => 'admin.staff.index',
        ],

        [
            'label' => 'Website',
            'zh' => '网站管理',
            'icon' => 'globe',
            'permission' => 'website.manage',
            'route' => 'admin.website.index',
        ],

        [
            'label' => 'Settings',
            'zh' => '系统设置',
            'icon' => 'settings',
            'permission' => 'settings.view',
            'route' => 'admin.settings.index',
        ],

    ],

];
