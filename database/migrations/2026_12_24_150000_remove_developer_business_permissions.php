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

            // Fresh installations may not have seeded roles yet.
            if ($role === null) {
                return;
            }

            DB::table('role_has_permissions')
                ->where('role_id', $role->id)
                ->delete();

            DB::table('user_role_permissions')
                ->where('role_id', $role->id)
                ->delete();

            $assignments = DB::table('organization_user_roles')
                ->where('role_id', $role->id)
                ->pluck('id');

            DB::table('organization_role_permissions')
                ->whereIn(
                    'organization_user_role_id',
                    $assignments
                )
                ->delete();
        });

        app(PermissionRegistrar::class)
            ->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException(
            'Developer business permissions must not be automatically restored.'
        );
    }
};
