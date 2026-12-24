<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserRolePermission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class StaffPermissionService
{
    public function __construct(
        private AuditLogService $audit
    ) {}

    public function change(
        User $actor,
        User $target,
        string $roleName,
        string $permissionName,
        bool $grant,
        Request $request
    ): void {
        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

        DB::transaction(function () use (
            $actor,
            $target,
            $roleName,
            $permissionName,
            $grant,
            $request
        ) {
            $accounts = User::query()
                ->whereIn('id', [$actor->id, $target->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $actor = $accounts->get($actor->id);
            $target = $accounts->get($target->id);

            abort_unless($actor && $target, 404);

            Gate::forUser($actor)->authorize(
                'staff-policy.view-permissions',
                $target
            );

            Gate::forUser($actor)->authorize(
                $grant
                    ? 'staff-policy.assign-permission'
                    : 'staff-policy.revoke-permission',
                [$target, $permissionName, $roleName]
            );

            $role = Role::findByName($roleName, 'web');

            $permission = Permission::findByName(
                $permissionName,
                'web'
            );

            abort_unless(
                $target->roles()
                    ->where('roles.id', $role->id)
                    ->exists(),
                403
            );

            $query = UserRolePermission::query()
                ->where('user_id', $target->id)
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id);

            if ($grant) {
                if ($role->permissions()
                    ->where('permissions.id', $permission->id)
                    ->exists()) {
                    return;
                }

                if ($query->exists()) {
                    return;
                }

                $record = new UserRolePermission;

                $record->forceFill([
                    'user_id' => $target->id,
                    'role_id' => $role->id,
                    'permission_id' => $permission->id,
                    'granted_by' => $actor->id,
                ])->saveOrFail();

            } else {
                if (! $query->delete()) {
                    return;
                }
            }

            app(OrganizationPermissionSyncService::class)
                ->sync($target);

            $this->audit->record(
                module: 'permissions',
                action: $grant ? 'granted' : 'revoked',
                actor: $actor,
                subject: $target,
                oldValues: [
                    'roles' => [$roleName],
                    'direct_permissions' => $grant
                        ? []
                        : [$permissionName],
                ],
                newValues: [
                    'roles' => [$roleName],
                    'direct_permissions' => $grant
                        ? [$permissionName]
                        : [],
                ],
                request: $request
            );
        }, 3);
    }
}
