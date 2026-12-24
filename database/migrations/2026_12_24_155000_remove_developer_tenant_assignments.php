<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $role = DB::table('roles')
                ->where('name', 'developer')
                ->where('guard_name', 'web')
                ->lockForUpdate()
                ->first();

            if ($role === null) {
                return;
            }

            $assignments = DB::table('organization_user_roles')
                ->where('role_id', $role->id)
                ->lockForUpdate()
                ->pluck('id');

            DB::table('organization_role_permissions')
                ->whereIn(
                    'organization_user_role_id',
                    $assignments
                )
                ->delete();

            DB::table('organization_user_roles')
                ->whereIn('id', $assignments)
                ->where('role_id', $role->id)
                ->delete();
        });

        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException(
            'Developer tenant assignments must not be automatically restored.'
        );
    }
};
