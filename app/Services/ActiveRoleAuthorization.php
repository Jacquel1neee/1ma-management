<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ActiveRoleAuthorization
{
    public function __construct(
        private ActiveRoleContext $context
    ) {}

    public function role(User $user): ?string
    {
        $request = app('request');

        if (
            ! $request instanceof Request
            || ! $request->hasSession()
            || $request->session()->exists(config('platform.session_key'))
            || ! $request->attributes->has('active_role')
        ) {
            return null;
        }

        $authenticated = $request->user();

        if (
            ! $authenticated instanceof User
            || ! $authenticated->is($user)
        ) {
            return null;
        }

        $fresh = User::query()->find($user->getKey());

        if (
            ! $fresh
            || ! $fresh->isActive()
            || $fresh->must_change_password
        ) {
            return null;
        }

        $role = config('organization.authorization_enabled', false)
            ? app(OrganizationAuthorization::class)->role(
                $fresh,
                $request->session()
            )
            : $this->context->resolve(
                $fresh,
                $request->session()
            );

        if (
            $role !== $request->attributes->get('active_role')
        ) {
            return null;
        }

        return $role;
    }

    public function permissions(User $user): Collection
    {
        $role = $this->role($user);

        if ($role === null || $role === 'developer') {
            return collect();
        }

        $fresh = User::query()->find($user->getKey());

        if (! $fresh) {
            return collect();
        }

        if (config('organization.authorization_enabled', false)) {
            return app(OrganizationAuthorization::class)
                ->permissions($fresh, app('request')->session());
        }

        return $this->context->permissionsFor(
            $fresh,
            $role
        );
    }

    public function allows(
        User $user,
        string $permission
    ): bool {
        return $this->permissions($user)
            ->containsStrict($permission);
    }

    public function hasRole(
        User $user,
        string $role
    ): bool {
        return $this->role($user) === $role;
    }

    public function hasAnyRole(
        User $user,
        array $roles
    ): bool {
        return in_array(
            $this->role($user),
            $roles,
            true
        );
    }

    public function isStaff(User $user): bool
    {
        return $this->hasAnyRole($user, [
            'owner',
            'admin',
            'coach',
        ]);
    }

    public function isManagement(User $user): bool
    {
        return $this->hasAnyRole($user, [
            'owner',
            'admin',
        ]);
    }

    public function rank(User $user): int
    {
        return $this->context->rank(
            $this->role($user)
        );
    }

    public function portal(User $user): ?string
    {
        return $this->context->portal(
            $this->role($user)
        );
    }
}
