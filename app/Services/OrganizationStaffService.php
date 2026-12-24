<?php

namespace App\Services;

use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class OrganizationStaffService
{
    public function query(int $organizationId): Builder
    {
        return OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->whereHas('organization', fn ($query) => $query->where('is_active', true)
            )
            ->whereHas('assignedRoles.role', fn ($query) => $query->where('guard_name', 'web')
                ->where('name', '!=', 'developer')
                ->whereIn(
                    'name',
                    config('active-role.staff_roles', [])
                )
            );
    }

    public function membership(
        int $organizationId,
        User $user
    ): ?OrganizationMembership {
        return $this->query($organizationId)
            ->where('user_id', $user->getKey())
            ->first();
    }

    public function roles(
        int $organizationId,
        User $user
    ): Collection {
        $membership = $this->membership(
            $organizationId,
            $user
        );

        if (! $membership) {
            return collect();
        }

        return $membership->assignedRoles()
            ->with('role')
            ->get()
            ->pluck('role')
            ->filter()
            ->where('guard_name', 'web')
            ->where('name', '!=', 'developer')
            ->whereIn(
                'name',
                array_keys(config('active-role.roles', []))
            )
            ->values();
    }

    public function rank(
        int $organizationId,
        User $user
    ): int {
        return (int) $this->roles($organizationId, $user)
            ->map(fn ($role) => config("active-role.roles.{$role->name}.rank", 0)
            )
            ->max();
    }

    public function assignment(
        int $organizationId,
        User $user,
        string $role
    ): ?OrganizationUserRole {
        if ($role === 'developer') {
            return null;
        }

        $membership = $this->membership(
            $organizationId,
            $user
        );

        if (! $membership) {
            return null;
        }

        return $membership->assignedRoles()
            ->whereHas('role', fn ($query) => $query->where('guard_name', 'web')
                ->where('name', $role)
            )
            ->first();
    }

    public function assignedPermissions(
        int $organizationId,
        User $user
    ): Collection {
        $membership = $this->membership(
            $organizationId,
            $user
        );

        if (! $membership) {
            return collect();
        }

        $assignments = $membership->assignedRoles()
            ->whereHas('role', fn ($query) => $query->where('guard_name', 'web')
                ->where('name', '!=', 'developer')
                ->whereIn(
                    'name',
                    array_keys(config('active-role.roles', []))
                )
            )
            ->with([
                'role.permissions',
                'customPermissions.permission',
            ])
            ->get();

        return $assignments
            ->flatMap(fn ($assignment) => $assignment->role->permissions->concat(
                $assignment->customPermissions
                    ->pluck('permission')
                    ->filter()
            )
            )
            ->where('guard_name', 'web')
            ->pluck('name')
            ->unique()
            ->sort()
            ->values();
    }

    public function isLastActiveOwner(
        int $organizationId,
        User $user
    ): bool {
        $owners = $this->query($organizationId)
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->where('is_active', true)
            )
            ->whereHas('assignedRoles.role', fn ($query) => $query->where('guard_name', 'web')
                ->where('name', 'owner')
            );

        if (! (clone $owners)
            ->where('user_id', $user->getKey())
            ->exists()) {
            return false;
        }

        return ! $owners
            ->where('user_id', '!=', $user->getKey())
            ->exists();
    }
}
