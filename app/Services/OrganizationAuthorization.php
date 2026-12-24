<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;

class OrganizationAuthorization
{
    public function __construct(
        private OrganizationContext $organizations,
        private ActiveRoleContext $roles
    ) {}

    public function availableRoles(
        User $user,
        Session $session
    ): Collection {
        $membership = $this->organizations->resolve(
            $user,
            $session
        );

        if (! $membership) {
            return collect();
        }

        return $this->organizations->availableRoles(
            $user,
            $membership->organization_id
        );
    }

    public function role(
        User $user,
        Session $session
    ): ?string {
        $available = $this->availableRoles(
            $user,
            $session
        );

        if ($available->isEmpty()) {
            return null;
        }

        $key = config('active-role.session_key');

        if (! $session->exists($key)) {
            return $available
                ->sortBy(fn (string $role) => [
                    $this->roles->rank($role),
                    $role,
                ])
                ->first();
        }

        $context = $session->get($key);

        if (
            ! is_array($context)
            || ($context['user_id'] ?? null) !== $user->getKey()
            || ! is_string($context['role'] ?? null)
            || ! $available->containsStrict($context['role'])
        ) {
            return null;
        }

        return $context['role'];
    }

    public function permissions(
        User $user,
        Session $session
    ): Collection {
        $membership = $this->organizations->resolve(
            $user,
            $session
        );

        $role = $this->role($user, $session);

        if (! $membership || $role === null) {
            return collect();
        }

        return $this->organizations->permissionsFor(
            $user,
            $membership->organization_id,
            $role
        );
    }

    public function allows(
        User $user,
        Session $session,
        string $permission
    ): bool {
        return $this->permissions($user, $session)
            ->containsStrict($permission);
    }
}
