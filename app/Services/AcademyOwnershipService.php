<?php

namespace App\Services;

use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AcademyOwnershipService
{
    public function __construct(
        private OrganizationStaffAuthorization $staffAuthorization,
        private OrganizationAuthorization $organizationAuthorization
    ) {}

    private function activeOwners(int $organizationId): Builder
    {
        return OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereHas('organization', fn ($query) => $query
                ->where('is_active', true))
            ->whereHas('user', fn ($query) => $query
                ->where('is_active', true))
            ->whereHas('assignedRoles.role', fn ($query) => $query
                ->where('guard_name', 'web')
                ->where('name', 'owner'));
    }

    public function canManageOwnership(User $actor): bool
    {
        if (! config('organization.authorization_enabled', false)) {
            return false;
        }

        $request = app('request');

        if (! $request->hasSession()
            || $request->user()?->getKey() !== $actor->getKey()
            || $request->session()->exists(config('platform.session_key'))) {
            return false;
        }

        $organizationId = $this->staffAuthorization
            ->organizationId($actor);

        if ($organizationId === null) {
            return false;
        }

        $context = $request->session()->get(
            config('active-role.session_key')
        );

        if (! is_array($context)
            || ($context['user_id'] ?? null) !== $actor->getKey()
            || ($context['role'] ?? null) !== 'owner') {
            return false;
        }

        if ($this->organizationAuthorization->role(
            $actor,
            $request->session()
        ) !== 'owner') {
            return false;
        }

        return $this->activeOwners($organizationId)
            ->where('user_id', $actor->getKey())
            ->exists();
    }

    private function authorizedOrganizationId(User $actor): int
    {
        abort_unless($this->canManageOwnership($actor), 403);

        $organizationId = $this->staffAuthorization
            ->organizationId($actor);

        abort_if($organizationId === null, 403);

        return $organizationId;
    }

    public function owners(User $actor): Collection
    {
        $organizationId = $this->authorizedOrganizationId($actor);

        return OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->whereHas('assignedRoles.role', fn ($query) => $query
                ->where('guard_name', 'web')
                ->where('name', 'owner'))
            ->with('user:id,name,is_active,must_change_password')
            ->orderBy('id')
            ->get()
            ->map(fn (OrganizationMembership $membership) => [
                'membership_id' => $membership->id,
                'user_id' => $membership->user_id,
                'name' => $membership->user->name,
                'membership_active' => $membership->is_active,
                'account_active' => $membership->user->is_active,
                'password_change_required' => $membership->user->must_change_password,
            ]);
    }

    public function activeOwnerCount(User $actor): int
    {
        return $this->activeOwners(
            $this->authorizedOrganizationId($actor)
        )->count();
    }

    public function isLastActiveOwner(
        User $actor,
        User $target
    ): bool {
        $owners = $this->activeOwners(
            $this->authorizedOrganizationId($actor)
        );

        if (! (clone $owners)
            ->where('user_id', $target->getKey())
            ->exists()) {
            return false;
        }

        return ! $owners
            ->where('user_id', '!=', $target->getKey())
            ->exists();
    }
}
