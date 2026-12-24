<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationRolePermission;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

class OrganizationStaffPermissionService
{
    public function __construct(
        private OrganizationWriteTransaction $transaction,
        private OrganizationStaffService $staff,
        private AuditLogService $audit
    ) {}

    public function change(
        User $actor,
        User $target,
        string $role,
        string $permission,
        string $operation,
        Request $request
    ): void {
        if (! in_array($operation, ['grant', 'revoke'], true)) {
            throw ValidationException::withMessages([
                'operation' => 'Invalid permission operation.',
            ]);
        }

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $target,
                $role,
                $permission,
                $operation,
                $request
            ) {
                $freshTarget = User::query()
                    ->whereKey($target->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $membership = $this->staff
                    ->query($organization->id)
                    ->where('user_id', $freshTarget->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                Gate::forUser($freshActor)->authorize(
                    'staff-policy.view-permissions',
                    $freshTarget
                );

                $assignment = $membership->assignedRoles()
                    ->whereHas('role', function ($query) use ($role) {
                        $query->where('name', $role)
                            ->where('guard_name', 'web');
                    })
                    ->lockForUpdate()
                    ->first();

                if (! $assignment) {
                    throw ValidationException::withMessages([
                        'role' => 'Role is not assigned in this organization.',
                    ]);
                }

                $permissionModel = Permission::query()
                    ->where('name', $permission)
                    ->where('guard_name', 'web')
                    ->first();

                if (! $permissionModel) {
                    throw ValidationException::withMessages([
                        'permission' => 'Unknown permission.',
                    ]);
                }

                Gate::forUser($freshActor)->authorize(
                    $operation === 'grant'
                        ? 'staff-policy.assign-permission'
                        : 'staff-policy.revoke-permission',
                    [$freshTarget, $permission, $role]
                );

                $existing = $assignment->customPermissions()
                    ->where('permission_id', $permissionModel->id)
                    ->lockForUpdate()
                    ->first();

                $oldPermissions = $assignment->customPermissions()
                    ->with('permission')
                    ->get()
                    ->pluck('permission.name')
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if ($operation === 'grant') {
                    if (
                        $existing
                        || $assignment->role->permissions()
                            ->where('permissions.id', $permissionModel->id)
                            ->exists()
                    ) {
                        return;
                    }

                    $grant = new OrganizationRolePermission;

                    $grant->forceFill([
                        'organization_user_role_id' => $assignment->id,
                        'permission_id' => $permissionModel->id,
                        'granted_by' => $freshActor->id,
                    ])->saveOrFail();
                } else {
                    abort_unless($existing, 403);

                    $existing->deleteOrFail();
                }

                $newPermissions = $assignment->customPermissions()
                    ->with('permission')
                    ->get()
                    ->pluck('permission.name')
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $this->audit->record(
                    module: 'permissions',
                    action: $operation === 'grant'
                        ? 'granted'
                        : 'revoked',
                    actor: $freshActor,
                    subject: $assignment,
                    oldValues: [
                        'role' => $role,
                        'permissions' => $oldPermissions,
                    ],
                    newValues: [
                        'role' => $role,
                        'permissions' => $newPermissions,
                        'granted_permissions' => $operation === 'grant'
                            ? [$permission]
                            : [],
                        'revoked_permissions' => $operation === 'revoke'
                            ? [$permission]
                            : [],
                    ],
                    request: $request,
                    organizationId: $organization->id
                );
            }
        );
    }
}
