<?php

return [

    'capture_ip_address' => true,

    'capture_user_agent' => true,

    'modules' => [

        'access' => [
            'actions' => ['role_switched'],
            'fields' => ['active_role'],
        ],

        'staff' => [

            'actions' => [
                'created',
                'updated',
                'activated',
                'deactivated',
                'role_changed',
                'password_reset',
                'sessions_revoked',
            ],

            'fields' => [
                'name',
                'email',
                'roles',
                'is_active',
                'must_change_password',
                'created_by',
                'deactivated_by',
                'deactivated_at',
            ],

        ],

        'permissions' => [

            'actions' => [
                'granted',
                'revoked',
                'updated',
            ],

            'fields' => [
                'permissions',
                'direct_permissions',
                'granted_permissions',
                'revoked_permissions',
            ],

        ],

    ],

];
