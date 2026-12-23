<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();

        $modules = [
            'dashboard' => ['view'],

            'students' => [
                'view', 'create', 'update',
                'archive', 'export',
            ],

            'coaches' => [
                'view', 'create', 'update', 'archive',
            ],

            'attendance' => [
                'view', 'create', 'update', 'export',
            ],

            'teaching' => [
                'check-in', 'view-own', 'view-all',
                'approve', 'adjust',
            ],

            'memberships' => [
                'view', 'manage', 'adjust',
            ],

            'payments' => [
                'view', 'submit', 'approve',
                'reject', 'refund', 'export',
            ],

            'payroll' => [
                'view-own', 'view-all', 'manage-rates',
                'generate', 'approve', 'mark-paid', 'export',
            ],

            'grading' => [
                'view', 'manage', 'apply',
                'approve', 'record-results',
            ],

            'competitions' => [
                'view', 'manage', 'apply',
                'approve', 'record-results',
            ],

            'store' => [
                'view', 'purchase', 'manage-products',
                'manage-orders', 'manage-inventory',
            ],

            'notifications' => [
                'view', 'send', 'broadcast', 'manage',
            ],

            'website' => ['manage'],

            'trials' => ['apply', 'view', 'manage'],

            'family' => ['view-own', 'manage-own'],

            'profile' => ['view-own', 'update-own'],

            'users' => [
                'view', 'create', 'update', 'manage-status',
            ],

            'staff' => [
                'view', 'create-coach', 'create-admin',
                'update', 'manage-status',
            ],

            'permissions' => [
                'view', 'assign', 'revoke',
            ],

            'settings' => ['view', 'manage'],

            'audit' => ['view'],
        ];

        $permissions = [];

        foreach ($modules as $module => $actions) {
            foreach ($actions as $action) {
                $permissions[] = "$module.$action";
            }
        }

        $basic = [
            'profile.view-own',
            'profile.update-own',
            'notifications.view',
        ];

        $roles = [
            'developer' => $permissions,

            'owner' => $permissions,

            'admin' => $permissions,

            'coach' => array_merge($basic, [
                'dashboard.view',
                'students.view',
                'students.update',
                'attendance.view',
                'attendance.create',
                'attendance.update',
                'teaching.check-in',
                'teaching.view-own',
                'payroll.view-own',
                'grading.view',
                'grading.manage',
                'grading.approve',
                'grading.record-results',
                'competitions.view',
                'competitions.manage',
                'competitions.approve',
                'competitions.record-results',
            ]),

            'parent' => array_merge($basic, [
                'family.view-own',
                'family.manage-own',
                'payments.submit',
                'grading.view',
                'grading.apply',
                'competitions.view',
                'competitions.apply',
                'store.view',
                'store.purchase',
            ]),

            'student' => array_merge($basic, [
                'grading.view',
                'competitions.view',
                'store.view',
            ]),

            'customer' => array_merge($basic, [
                'store.view',
                'store.purchase',
            ]),
        ];

        DB::transaction(function () use ($permissions, $roles) {
            foreach ($permissions as $permission) {
                Permission::findOrCreate($permission, 'web');
            }

            foreach ($roles as $name => $allowed) {
                $role = Role::findOrCreate($name, 'web');

                $role->syncPermissions($allowed);
            }
        });

        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();

        $this->command?->info(
            count($roles).' roles configured.'
        );

        $this->command?->info(
            count($permissions).' permissions configured.'
        );
    }
}
