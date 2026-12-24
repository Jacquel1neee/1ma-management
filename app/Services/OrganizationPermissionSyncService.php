<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRolePermission;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

class OrganizationPermissionSyncService
{
    public function sync(User $user): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException(
                'Permission synchronization requires a transaction.'
            );
        }

        if (
            config('organization.authorization_enabled', false)
            || config('organization.switching_enabled', false)
            || Organization::query()->count() !== 1
        ) {
            throw new LogicException(
                'Legacy synchronization is restricted to single organization mode.'
            );
        }

        $organization = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $fresh = User::query()
            ->lockForUpdate()
            ->findOrFail($user->getKey());

        $roles = $fresh->roles()
            ->where('guard_name', 'web')
            ->where('name', '!=', 'developer')
            ->get();

        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $fresh->id)
            ->lockForUpdate()
            ->first();

        if (! $membership && $roles->isEmpty()) {
            return;
        }

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $organization->id,
                'user_id' => $fresh->id,
            ]);
        }

        $membership->forceFill([
            'is_active' => $fresh->is_active,
        ])->saveOrFail();

        $membership->assignedRoles()
            ->whereNotIn('role_id', $roles->pluck('id')->all())
            ->delete();

        foreach ($roles as $role) {
            $assignment = $membership->assignedRoles()
                ->where('role_id', $role->id)
                ->first();

            if (! $assignment) {
                $assignment = new OrganizationUserRole;

                $assignment->forceFill([
                    'membership_id' => $membership->id,
                    'role_id' => $role->id,
                ])->saveOrFail();
            }

            $legacyPermissions = $fresh->rolePermissions()
                ->where('role_id', $role->id)
                ->get();

            $assignment->customPermissions()
                ->whereNotIn(
                    'permission_id',
                    $legacyPermissions->pluck('permission_id')->all()
                )
                ->delete();

            foreach ($legacyPermissions as $permission) {
                $grant = $assignment->customPermissions()
                    ->where(
                        'permission_id',
                        $permission->permission_id
                    )
                    ->first();

                if (! $grant) {
                    $grant = new OrganizationRolePermission;

                    $grant->forceFill([
                        'organization_user_role_id' => $assignment->id,
                        'permission_id' => $permission->permission_id,
                    ]);
                }

                $grant->forceFill([
                    'granted_by' => $permission->granted_by,
                ])->saveOrFail();
            }
        }
    }
}
