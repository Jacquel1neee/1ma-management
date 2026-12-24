<?php

namespace App\Services;

use App\Models\User;
use Spatie\Permission\Models\Permission;

class ActiveRoleGate
{
    public function __construct(
        private ActiveRoleAuthorization $authorization,
        private OrganizationAuthorization $organizationAuthorization,
        private OrganizationContext $organizations
    ) {}

    public function check(
        User $user,
        string $ability
    ): ?bool {
        $isPermission = Permission::query()
            ->where('guard_name', 'web')
            ->where('name', $ability)
            ->exists();

        if (! $isPermission) {
            return null;
        }

        if (! config('organization.authorization_enabled', false)) {
            return $this->authorization->allows(
                $user,
                $ability
            );
        }

        $request = app('request');

        if (
            ! $request->hasSession()
            || $request->user()?->getKey() !== $user->getKey()
        ) {
            return false;
        }

        $membership = $this->organizations->resolve(
            $user,
            $request->session()
        );

        if (
            ! $membership
            || $request->attributes->get('organization_id')
                !== $membership->organization_id
        ) {
            return false;
        }

        $role = $this->organizationAuthorization->role(
            $user,
            $request->session()
        );

        if (
            $role === null
            || $request->attributes->get('active_role') !== $role
        ) {
            return false;
        }

        return $this->organizationAuthorization->allows(
            $user,
            $request->session(),
            $ability
        );
    }
}
