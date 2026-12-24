<?php

namespace App\Policies;

use App\Models\User;
use App\Services\StaffAuthorizationService;

class StaffPolicy
{
    public function __construct(
        private StaffAuthorizationService $authorization
    ) {}

    public function viewAny(User $actor): bool
    {
        return $this->authorization
            ->canViewStaff($actor);
    }

    public function view(
        User $actor,
        User $target
    ): bool {
        return $this->authorization
            ->canViewStaff($actor)
            && $target->isStaff();
    }

    public function create(
        User $actor,
        string $role
    ): bool {
        return $this->authorization
            ->canCreateStaff($actor, $role);
    }

    public function update(
        User $actor,
        User $target
    ): bool {
        return $this->authorization
            ->canUpdateStaff($actor, $target);
    }

    public function changeStatus(
        User $actor,
        User $target,
        bool $active
    ): bool {
        return $this->authorization
            ->canChangeStatus($actor, $target, $active);
    }

    public function viewPermissions(
        User $actor,
        User $target
    ): bool {
        return $this->authorization
            ->canViewPermissions($actor, $target);
    }

    public function assignPermission(
        User $actor,
        User $target,
        string $permission,
        ?string $role = null
    ): bool {
        return $this->authorization
            ->canAssignPermission(
                $actor,
                $target,
                $permission,
                $role
            );
    }

    public function revokePermission(
        User $actor,
        User $target,
        string $permission,
        ?string $role = null
    ): bool {
        return $this->authorization
            ->canRevokePermission(
                $actor,
                $target,
                $permission,
                $role
            );
    }
}
