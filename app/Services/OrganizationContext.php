<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;

class OrganizationContext
{
    public const SESSION_KEY = '1ma.active_organization';

    public function availableOrganizations(User $user): Collection
    {
        $fresh = User::query()->find($user->getKey());

        if (! $fresh || ! $fresh->is_active || $fresh->must_change_password) {
            return collect();
        }

        return Organization::query()
            ->where('is_active', true)
            ->whereHas('memberships', function ($query) use ($fresh) {
                $query->where('user_id', $fresh->id)
                    ->where('is_active', true)
                    ->whereHas('assignedRoles', function ($roles) {
                        $roles->whereHas('role', function ($role) {
                            $role->where('guard_name', 'web')
                                ->whereIn(
                                    'name',
                                    array_keys(config('active-role.roles'))
                                )
                                ->where('name', '!=', 'developer');
                        });
                    });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function membership(
        User $user,
        int $organizationId
    ): ?OrganizationMembership {
        if (! $this->availableOrganizations($user)->contains('id', $organizationId)) {
            return null;
        }

        return OrganizationMembership::query()
            ->where('user_id', $user->id)
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->first();
    }

    public function resolve(
        User $user,
        Session $session
    ): ?OrganizationMembership {
        if ($session->exists(config('platform.session_key'))) {
            return null;
        }

        $organizations = $this->availableOrganizations($user);

        if (! $session->exists(self::SESSION_KEY)) {
            if ($organizations->count() !== 1) {
                return null;
            }

            return $this->membership(
                $user,
                (int) $organizations->first()->id
            );
        }

        $context = $session->get(self::SESSION_KEY);

        if (
            ! is_array($context)
            || ($context['user_id'] ?? null) !== $user->getKey()
            || ! is_int($context['organization_id'] ?? null)
        ) {
            return null;
        }

        return $this->membership(
            $user,
            $context['organization_id']
        );
    }

    public function switchTo(
        User $user,
        Session $session,
        int $organizationId
    ): void {
        abort_if(
            $session->exists(config('platform.session_key')),
            403
        );

        abort_unless(
            config('organization.switching_enabled', false),
            403
        );

        abort_unless(
            $this->membership($user, $organizationId) !== null,
            403
        );

        $session->regenerate(true);

        $session->forget(config('active-role.session_key'));

        $session->put(self::SESSION_KEY, [
            'user_id' => $user->getKey(),
            'organization_id' => $organizationId,
        ]);
    }

    public function availableRoles(
        User $user,
        int $organizationId
    ): Collection {
        $membership = $this->membership($user, $organizationId);

        if (! $membership) {
            return collect();
        }

        return $membership->assignedRoles()
            ->with('role')
            ->get()
            ->pluck('role')
            ->filter(fn ($role) => $role
                && $role->guard_name === 'web'
                && $role->name !== 'developer'
                && array_key_exists(
                    $role->name,
                    config('active-role.roles')
                )
            )
            ->pluck('name')
            ->unique()
            ->values();
    }

    public function permissionsFor(
        User $user,
        int $organizationId,
        string $roleName
    ): Collection {
        if ($roleName === 'developer') {
            return collect();
        }

        $membership = $this->membership($user, $organizationId);

        if (
            ! $membership
            || ! array_key_exists(
                $roleName,
                config('active-role.roles')
            )
        ) {
            return collect();
        }

        $assignment = $membership->assignedRoles()
            ->whereHas('role', function ($query) use ($roleName) {
                $query->where('name', $roleName)
                    ->where('guard_name', 'web');
            })
            ->with([
                'role.permissions',
                'customPermissions.permission',
            ])
            ->first();

        if (! $assignment) {
            return collect();
        }

        $defaults = $assignment->role->permissions;

        $custom = $assignment->customPermissions
            ->pluck('permission')
            ->filter();

        return $defaults->concat($custom)
            ->filter(fn ($permission) => $permission->guard_name === 'web'
            )
            ->pluck('name')
            ->unique()
            ->sort()
            ->values();
    }
}
