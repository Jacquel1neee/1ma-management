<?php

namespace App\Services;

use App\Models\AcademyDeveloperGrant;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AcademyDeveloperGrantService
{
    public function __construct(
        private AcademyDelegationAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    public function grant(
        User $actor,
        int $organizationId,
        int $developerId,
        array $permissions,
        int $hours,
        string $reason,
        string $password,
        Request $request
    ): AcademyDeveloperGrant {
        $this->authorization->confirm(
            $actor,
            $organizationId,
            $password,
            $request
        );

        abort_if($actor->id === $developerId, 422);

        Validator::make([
            'permissions' => $permissions,
            'hours' => $hours,
            'reason' => trim($reason),
        ], [
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => [
                'required',
                'string',
                'distinct',
                Rule::in(
                    config('developer-business.scopes')
                ),
            ],
            'hours' => [
                'required',
                'integer',
                'min:1',
                'max:'.config('developer-business.maximum_hours'),
            ],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();

        sort($permissions);

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $organizationId,
                $developerId,
                $permissions,
                $hours,
                $reason,
                $password,
                $request
            ) {
                $this->authorization->confirm(
                    $freshActor,
                    $organizationId,
                    $password,
                    $request
                );

                abort_unless(
                    (int) $organization->id === $organizationId,
                    409
                );

                $developer = User::query()
                    ->whereKey($developerId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $developer->isDeveloper()
                    && $developer->is_active
                    && ! $developer->must_change_password,
                    422
                );

                // Avoid ambiguous overlapping grants.
                abort_if(
                    AcademyDeveloperGrant::query()
                        ->where('organization_id', $organizationId)
                        ->where('developer_user_id', $developerId)
                        ->whereNull('revoked_at')
                        ->where('expires_at', '>', now())
                        ->exists(),
                    409
                );

                $grant = new AcademyDeveloperGrant;

                $grant->forceFill([
                    'organization_id' => $organizationId,
                    'developer_user_id' => $developerId,
                    'granted_by' => $freshActor->id,
                    'permissions' => $permissions,
                    'reason' => trim($reason),
                    'expires_at' => now()->addHours($hours),
                ])->saveOrFail();

                $this->audit->record(
                    module: 'developer_grant',
                    action: 'created',
                    actor: $freshActor,
                    subject: $grant,
                    newValues: [
                        'developer_user_id' => $developerId,
                        'permissions' => $permissions,
                        'status' => 'active',
                        'expires_at' => $grant->expires_at
                            ->toIso8601String(),
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return $grant;
            }
        );
    }

    public function revoke(
        User $actor,
        int $organizationId,
        int $grantId,
        string $password,
        Request $request
    ): void {
        $this->authorization->confirm(
            $actor,
            $organizationId,
            $password,
            $request
        );

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $organizationId,
                $grantId,
                $password,
                $request
            ) {
                $this->authorization->confirm(
                    $freshActor,
                    $organizationId,
                    $password,
                    $request
                );

                abort_unless(
                    (int) $organization->id === $organizationId,
                    409
                );

                $grant = AcademyDeveloperGrant::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($grantId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($grant->revoked_at !== null) {
                    return;
                }

                $grant->forceFill([
                    'revoked_at' => now(),
                    'revoked_by' => $freshActor->id,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'developer_grant',
                    action: 'revoked',
                    actor: $freshActor,
                    subject: $grant,
                    newValues: ['status' => 'revoked'],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    /*
     * Record eligibility only.
     *
     * This method deliberately does not grant access to a
     * business endpoint or modify the existing RBAC Gate.
     */
    public function hasEffectiveGrant(
        User $developer,
        int $organizationId,
        string $permission
    ): bool {
        return $this->effectiveGrant(
            $developer,
            $organizationId,
            $permission
        ) !== null;
    }

    public function effectiveGrant(
        User $developer,
        int $organizationId,
        string $permission
    ): ?AcademyDeveloperGrant {
        if (
            ! config('organization.authorization_enabled', false)
            || $organizationId < 1
            || ! in_array(
                $permission,
                config('developer-business.scopes', []),
                true
            )
        ) {
            return null;
        }

        $fresh = User::query()->find($developer->id);

        if (
            ! $fresh
            || ! app(PlatformDeveloperAuthorization::class)
                ->eligible($fresh)
        ) {
            return null;
        }

        if (! Organization::query()
            ->whereKey($organizationId)
            ->where('is_active', true)
            ->exists()) {
            return null;
        }

        $grants = AcademyDeveloperGrant::query()
            ->where('organization_id', $organizationId)
            ->where('developer_user_id', $fresh->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->limit(2)
            ->get();

        // Ambiguous overlapping grants must fail closed.
        if ($grants->count() !== 1) {
            return null;
        }

        $grant = $grants->first();

        if (
            (int) $grant->granted_by === (int) $fresh->id
            || ! is_array($grant->permissions)
            || ! array_is_list($grant->permissions)
            || ! in_array(
                $permission,
                $grant->permissions,
                true
            )
        ) {
            return null;
        }

        foreach ($grant->permissions as $scope) {
            if (
                ! is_string($scope)
                || ! in_array(
                    $scope,
                    config('developer-business.scopes', []),
                    true
                )
            ) {
                return null;
            }
        }

        $validIssuer = OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $grant->granted_by)
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query
                ->where('is_active', true)
                ->where('must_change_password', false)
                ->whereDoesntHave(
                    'roles',
                    fn ($role) => $role
                        ->where('name', 'developer')
                        ->where('guard_name', 'web')
                ))
            ->whereHas(
                'assignedRoles.role',
                fn ($query) => $query
                    ->where('name', 'owner')
                    ->where('guard_name', 'web')
            )
            ->exists();

        return $validIssuer ? $grant : null;
    }
}
