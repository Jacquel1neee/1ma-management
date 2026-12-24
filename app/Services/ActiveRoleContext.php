<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;

class ActiveRoleContext
{
    public function availableRoles(User $user): Collection
    {
        if (! $user->isActive()) {
            return collect();
        }

        return $user->roles()
            ->where('guard_name', 'web')
            ->whereIn(
                'name',
                array_keys(config('active-role.roles', []))
            )
            ->pluck('name')
            ->values();
    }

    public function defaultRole(User $user): ?string
    {
        return $this->availableRoles($user)
            ->sortBy(fn (string $role) => [
                $this->rank($role),
                $role,
            ])
            ->first();
    }

    public function rank(?string $role): int
    {
        return (int) config(
            "active-role.roles.{$role}.rank",
            0
        );
    }

    public function ownsRole(
        User $user,
        string $role
    ): bool {
        return $this->availableRoles($user)
            ->containsStrict($role);
    }

    public function resolve(
        User $user,
        Session $session
    ): ?string {

        if ($session->exists(config('platform.session_key'))) {
            return null;
        }

        if (
            ! $user->isActive()
            || $user->must_change_password
        ) {
            return null;
        }

        $key = config('active-role.session_key');

        if (! $session->exists($key)) {
            return $this->defaultRole($user);
        }

        $context = $session->get($key);

        if (
            ! is_array($context)
            || ($context['user_id'] ?? null) !== $user->getKey()
            || ! is_string($context['role'] ?? null)
        ) {
            return null;
        }

        return $this->ownsRole($user, $context['role'])
            ? $context['role']
            : null;
    }

    public function permissionsFor(
        User $user,
        ?string $role
    ): Collection {
        if (
            ! $user->isActive()
            || $user->must_change_password
            || $role === null
            || $role === 'developer'
        ) {
            return collect();
        }

        $assignedRole = $user->roles()
            ->where('guard_name', 'web')
            ->where('name', $role)
            ->first();

        if (
            ! $assignedRole
            || ! array_key_exists(
                $role,
                config('active-role.roles', [])
            )
        ) {
            return collect();
        }

        $defaultPermissions = $assignedRole
            ->permissions()
            ->where('guard_name', 'web')
            ->pluck('name');

        $customPermissions = $user->rolePermissions()
            ->where('role_id', $assignedRole->getKey())
            ->whereHas('permission', function ($query) {
                $query->where('guard_name', 'web');
            })
            ->with('permission')
            ->get()
            ->pluck('permission.name')
            ->filter();

        return $defaultPermissions
            ->merge($customPermissions)
            ->unique()
            ->sort()
            ->values();
    }

    public function effectivePermissions(
        User $user,
        Session $session
    ): Collection {
        return $this->permissionsFor(
            $user,
            $this->resolve($user, $session)
        );
    }

    public function allows(
        User $user,
        Session $session,
        string $permission
    ): bool {
        return $this->effectivePermissions($user, $session)
            ->containsStrict($permission);
    }

    public function portal(?string $role): ?string
    {
        if ($role === null) {
            return null;
        }

        return config(
            "active-role.roles.{$role}.portal"
        );
    }
}
