<?php

namespace App\Policies;

use App\Models\User;
use App\Services\OrganizationStaffAuthorization;
use App\Services\StaffAuthorizationService;

class StaffPolicy
{
    public function __construct(
        private StaffAuthorizationService $authorization,
        private OrganizationStaffAuthorization $organizationAuthorization
    ) {}

    public function viewAny(User $actor): bool
    {
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canViewStaff($actor);
        }

        return $this->authorization
            ->canViewStaff($actor);
    }

    public function view(
        User $actor,
        User $target
    ): bool {
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canViewTarget($actor, $target);
        }

        return $this->authorization
            ->canViewStaff($actor)
            && $target->isStaff();
    }

    public function create(
        User $actor,
        string $role
    ): bool {
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canCreateStaff($actor, $role);
        }

        return $this->authorization
            ->canCreateStaff($actor, $role);
    }

    public function update(
        User $actor,
        User $target
    ): bool {
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canUpdateStaff($actor, $target);
        }

        return $this->authorization
            ->canUpdateStaff($actor, $target);
    }

    public function changeStatus(
        User $actor,
        User $target,
        bool $active
    ): bool {
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canChangeStatus($actor, $target, $active);
        }

        return $this->authorization
            ->canChangeStatus($actor, $target, $active);
    }

    public function viewPermissions(
        User $actor,
        User $target
    ): bool {
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canViewPermissions($actor, $target);
        }

        return $this->authorization
            ->canViewPermissions($actor, $target);
    }

    public function assignPermission(
        User $actor,
        User $target,
        string $permission,
        ?string $role = null
    ): bool {
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canAssignPermission($actor, $target, $permission, $role);
        }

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
        if (config('organization.authorization_enabled', false)) {
            return $this->organizationAuthorization->canRevokePermission($actor, $target, $permission, $role);
        }

        return $this->authorization
            ->canRevokePermission(
                $actor,
                $target,
                $permission,
                $role
            );
    }
}
