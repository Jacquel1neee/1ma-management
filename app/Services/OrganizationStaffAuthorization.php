<?php

namespace App\Services;

use App\Models\User;
use Spatie\Permission\Models\Permission;

class OrganizationStaffAuthorization
{
    public function __construct(
        private ActiveRoleAuthorization $authorization,
        private OrganizationContext $organizations,
        private OrganizationStaffService $staff
    ) {}

    public function organizationId(User $actor): ?int
    {
        $request = app('request');

        if (
            ! $request->hasSession()
            || $request->user()?->getKey() !== $actor->getKey()
        ) {
            return null;
        }

        $membership = $this->organizations->resolve(
            $actor,
            $request->session()
        );

        if (
            ! $membership
            || $request->attributes->get('organization_id')
                !== $membership->organization_id
        ) {
            return null;
        }

        return (int) $membership->organization_id;
    }

    public function canViewStaff(User $actor): bool
    {
        return $this->organizationId($actor) !== null
            && $this->authorization->isStaff($actor)
            && $this->authorization->allows($actor, 'staff.view');
    }

    public function canViewTarget(
        User $actor,
        User $target
    ): bool {
        $organizationId = $this->organizationId($actor);

        return $organizationId !== null
            && $this->canViewStaff($actor)
            && $this->staff->membership(
                $organizationId,
                $target
            ) !== null;
    }

    public function canCreateStaff(
        User $actor,
        string $role
    ): bool {
        if (
            $this->organizationId($actor) === null
            || ! $this->authorization->isStaff($actor)
        ) {
            return false;
        }

        return match ($role) {
            'coach' => $this->authorization->allows(
                $actor,
                'staff.create-coach'
            ),
            'admin' => $this->authorization->isManagement($actor)
                && $this->authorization->allows(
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
        $organizationId = $this->organizationId($actor);

        if (
            $organizationId === null
            || ! $this->authorization->isStaff($actor)
            || $actor->getKey() === $target->getKey()
            || ! $this->staff->membership(
                $organizationId,
                $target
            )
        ) {
            return false;
        }

        $roles = $this->staff
            ->roles($organizationId, $target)
            ->pluck('name');

        if ($roles->contains('developer')) {
            return false;
        }

        if (
            $roles->contains('owner')
            && ! $this->authorization->hasRole(
                $actor,
                'developer'
            )
        ) {
            return false;
        }

        if (
            $this->authorization->rank($actor)
            < $this->staff->rank($organizationId, $target)
        ) {
            return false;
        }

        if (! $this->authorization->isManagement($actor)) {
            return $this->staff
                ->assignedPermissions($organizationId, $target)
                ->diff($this->authorization->permissions($actor))
                ->isEmpty();
        }

        return true;
    }

    public function canUpdateStaff(
        User $actor,
        User $target
    ): bool {
        return $this->canManageTarget($actor, $target)
            && $this->authorization->allows(
                $actor,
                'staff.update'
            );
    }

    public function canChangeStatus(
        User $actor,
        User $target,
        bool $active
    ): bool {
        $organizationId = $this->organizationId($actor);

        return $organizationId !== null
            && $this->canManageTarget($actor, $target)
            && $this->authorization->allows(
                $actor,
                'staff.manage-status'
            )
            && (
                $active
                || ! $this->staff->isLastActiveOwner(
                    $organizationId,
                    $target
                )
            );
    }

    public function canViewPermissions(
        User $actor,
        User $target
    ): bool {
        return $this->canViewTarget($actor, $target)
            && $this->authorization->allows(
                $actor,
                'permissions.view'
            );
    }

    private function canDelegate(
        User $actor,
        User $target,
        string $permission,
        ?string $role,
        string $ability
    ): bool {
        $organizationId = $this->organizationId($actor);

        if (
            $organizationId === null
            || ! $this->canManageTarget($actor, $target)
            || ! $this->authorization->allows($actor, $ability)
            || ! $this->authorization->allows($actor, $permission)
            || ! in_array(
                $role,
                config('active-role.staff_roles', []),
                true
            )
            || ! $this->staff->assignment(
                $organizationId,
                $target,
                $role
            )
            || ! Permission::query()
                ->where('guard_name', 'web')
                ->where('name', $permission)
                ->exists()
        ) {
            return false;
        }

        if (! $this->authorization->isManagement($actor)) {
            foreach ([
                'staff.',
                'permissions.',
                'users.',
                'settings.',
                'audit.',
            ] as $prefix) {
                if (str_starts_with($permission, $prefix)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function canAssignPermission(
        User $actor,
        User $target,
        string $permission,
        ?string $role = null
    ): bool {
        return $this->canDelegate(
            $actor,
            $target,
            $permission,
            $role,
            'permissions.assign'
        );
    }

    public function canRevokePermission(
        User $actor,
        User $target,
        string $permission,
        ?string $role = null
    ): bool {
        if (! $this->canDelegate(
            $actor,
            $target,
            $permission,
            $role,
            'permissions.revoke'
        )) {
            return false;
        }

        $assignment = $this->staff->assignment(
            $this->organizationId($actor),
            $target,
            $role
        );

        return $assignment !== null
            && $assignment->customPermissions()
                ->whereHas(
                    'permission',
                    fn ($query) => $query
                        ->where('guard_name', 'web')
                        ->where('name', $permission)
                )
                ->exists();
    }
}
