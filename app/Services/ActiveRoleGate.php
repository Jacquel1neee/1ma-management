<?php

namespace App\Services;

use App\Models\User;
use Spatie\Permission\Models\Permission;

class ActiveRoleGate
{
    public function __construct(
        private ActiveRoleAuthorization $authorization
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

        return $this->authorization->allows(
            $user,
            $ability
        );
    }
}
