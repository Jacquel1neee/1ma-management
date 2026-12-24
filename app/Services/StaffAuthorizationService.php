<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;

class StaffAuthorizationService
{
    public function __construct(
        private ActiveRoleAuthorization $authorization
    ) {}

    public function rank(User $user): int
    {
        return (int) $user->roles()
            ->where('guard_name', 'web')
            ->pluck('name')
            ->map(fn ($role) => config("active-role.roles.{$role}.rank", 0)
            )
            ->max();
    }

    private function canAct(User $actor): bool
    {
        return $this->authorization->isStaff($actor);
    }

    private function allows(
        User $actor,
        string $permission
    ): bool {
        return $this->authorization->allows(
            $actor,
            $permission
        );
    }

    private function assignedPermissions(
        User $target
    ): Collection {
        $roles = $target->roles()
            ->where('guard_name', 'web')
            ->with('permissions')
            ->get();

        $defaults = $roles
            ->flatMap(fn ($role) => $role->permissions)
            ->where('guard_name', 'web')
            ->pluck('name');

        $custom = $target->rolePermissions()
            ->whereIn('role_id', $roles->pluck('id'))
            ->with('permission')
            ->get()
            ->pluck('permission')
            ->filter()
            ->where('guard_name', 'web')
            ->pluck('name');

        return $defaults
            ->merge($custom)
            ->unique()
            ->values();
    }

    public function canViewStaff(User $actor): bool
    {
        return $this->canAct($actor)
            && $this->allows($actor, 'staff.view');
    }

    public function canCreateStaff(
        User $actor,
        string $role
    ): bool {
        if (! $this->canAct($actor)) {
            return false;
        }

        return match ($role) {
            'coach' => $this->allows(
                $actor,
                'staff.create-coach'
            ),
            'admin' => $this->authorization
                ->isManagement($actor)
                && $this->allows(
                    $actor,
                    'staff.create-admin'
                ),
            default => false,
        };
    }

    public function canManageTarget(
        User $actor,
        User $target
    ): bool {
        if (! $this->canAct($actor)) {
            return false;
        }

        if ($actor->is($target)) {
            return false;
        }

        $target = User::query()->find($target->getKey());

        if (
            ! $target
            || ! $target->isStaff()
            || $target->isDeveloper()
        ) {
            return false;
        }

        if (
            $target->isOwner()
            && ! $this->authorization
                ->hasRole($actor, 'developer')
        ) {
            return false;
        }

        if (
            $this->authorization->rank($actor)
            < $this->rank($target)
        ) {
            return false;
        }

        if (
            ! $this->authorization->isManagement($actor)
            && $this->assignedPermissions($target)
                ->diff(
                    $this->authorization->permissions($actor)
                )
                ->isNotEmpty()
        ) {
            return false;
        }

        return true;
    }

    public function canUpdateStaff(
        User $actor,
        User $target
    ): bool {
        return $this->canManageTarget($actor, $target)
            && $this->allows($actor, 'staff.update');
    }

    public function isLastActiveOwner(User $target): bool
    {
        $target = User::query()->find($target->getKey());

        return $target
            && $target->isOwner()
            && $target->isActive()
            && ! User::query()
                ->role('owner')
                ->where('is_active', true)
                ->whereKeyNot($target->getKey())
                ->exists();
    }

    public function canChangeStatus(
        User $actor,
        User $target,
        bool $active
    ): bool {
        if (
            ! $this->canManageTarget($actor, $target)
            || ! $this->allows(
                $actor,
                'staff.manage-status'
            )
        ) {
            return false;
        }

        return $active
            || ! $this->isLastActiveOwner($target);
    }

    public function canViewPermissions(
        User $actor,
        User $target
    ): bool {
        return $this->canViewStaff($actor)
            && $target->isStaff()
            && $this->allows($actor, 'permissions.view');
    }

    public function isDelegationRestricted(
        string $permission
    ): bool {
        foreach ([
            'staff.',
            'permissions.',
            'users.',
            'settings.',
            'audit.',
        ] as $prefix) {
            if (str_starts_with($permission, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function canAssignPermission(
        User $actor,
        User $target,
        string $permission,
        ?string $role = null
    ): bool {
        if (
            ! $role
            || ! $this->canManageTarget($actor, $target)
            || ! $this->allows($actor, 'permissions.assign')
            || ! $this->allows($actor, $permission)
        ) {
            return false;
        }

        if (
            ! $this->authorization->isManagement($actor)
            && $this->isDelegationRestricted($permission)
        ) {
            return false;
        }

        if (! in_array(
            $role,
            config('active-role.staff_roles', []),
            true
        )) {
            return false;
        }

        $assignedRole = $target->roles()
            ->where('guard_name', 'web')
            ->where('name', $role)
            ->first();

        if (! $assignedRole) {
            return false;
        }

        return Permission::query()
            ->where('guard_name', 'web')
            ->where('name', $permission)
            ->exists();
    }

    public function canRevokePermission(
        User $actor,
        User $target,
        string $permission,
        ?string $role = null
    ): bool {
        if (
            ! $role
            || ! $this->canManageTarget($actor, $target)
            || ! $this->allows($actor, 'permissions.revoke')
            || ! $this->allows($actor, $permission)
        ) {
            return false;
        }

        if (
            ! $this->authorization->isManagement($actor)
            && $this->isDelegationRestricted($permission)
        ) {
            return false;
        }

        if (! in_array(
            $role,
            config('active-role.staff_roles', []),
            true
        )) {
            return false;
        }

        $assignedRole = $target->roles()
            ->where('guard_name', 'web')
            ->where('name', $role)
            ->first();

        if (! $assignedRole) {
            return false;
        }

        return $target->rolePermissions()
            ->where('role_id', $assignedRole->id)
            ->whereHas('permission', fn ($query) => $query->where('name', $permission)
                ->where('guard_name', 'web')
            )
            ->exists();
    }
}
