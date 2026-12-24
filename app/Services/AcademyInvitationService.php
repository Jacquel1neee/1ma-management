<?php

namespace App\Services;

use App\Models\AcademyInvitation;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class AcademyInvitationService
{
    public function __construct(
        private AcademyDelegationAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    public function canViewInbox(
        Request $request
    ): bool {
        $actor = $request->user();

        return config(
            'organization.authorization_enabled',
            false
        )
            && $actor instanceof User
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper()
            && $request->hasSession()
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->attributes->get(
                'platform_active'
            ) !== true;
    }

    public function pendingFor(
        User $actor
    ): Builder {
        $activeAcademy = Organization::query()
            ->whereColumn(
                'organizations.id',
                'academy_invitations.organization_id'
            )
            ->where('is_active', true);

        $activeIssuer = OrganizationMembership::query()
            ->whereColumn(
                'organization_memberships.organization_id',
                'academy_invitations.organization_id'
            )
            ->whereColumn(
                'organization_memberships.user_id',
                'academy_invitations.invited_by'
            )
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query
                ->where('is_active', true)
                ->where('must_change_password', false))
            ->whereHas(
                'assignedRoles.role',
                fn ($query) => $query
                    ->where('name', 'owner')
                    ->where('guard_name', 'web')
            );

        return AcademyInvitation::query()
            ->where('target_user_id', $actor->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->whereExists($activeAcademy->toBase())
            ->whereExists($activeIssuer->toBase());
    }

    public function inviteByEmail(
        User $actor,
        int $organizationId,
        string $email,
        string $role,
        string $password,
        Request $request
    ): AcademyInvitation {
        // Authenticate the owner before performing
        // any account lookup.
        $this->authorization->confirm(
            $actor,
            $organizationId,
            $password,
            $request
        );

        $normalized = Str::lower(trim($email));

        $targets = User::query()
            ->whereRaw(
                'LOWER(email) = ?',
                [$normalized]
            )
            ->where('is_active', true)
            ->where('must_change_password', false)
            ->limit(2)
            ->get();

        if (
            $targets->count() !== 1
            || $targets->first()->isDeveloper()
            || $targets->first()->id === $actor->id
        ) {
            throw ValidationException::withMessages([
                'target_email' => 'This account is unavailable for invitation.',
            ]);
        }

        return $this->invite(
            $actor,
            $organizationId,
            (int) $targets->first()->id,
            $role,
            $password,
            $request
        );
    }

    public function invite(
        User $actor,
        int $organizationId,
        int $targetUserId,
        string $role,
        string $password,
        Request $request
    ): AcademyInvitation {
        $this->authorization->confirm(
            $actor,
            $organizationId,
            $password,
            $request
        );

        abort_unless(
            in_array($role, ['owner', 'admin', 'coach'], true),
            422
        );

        abort_if($actor->id === $targetUserId, 422);

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $organizationId,
                $targetUserId,
                $role,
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

                $target = User::query()
                    ->whereKey($targetUserId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $target->is_active
                    && ! $target->must_change_password,
                    422
                );

                // Developers must use independent business grants.
                abort_if($target->isDeveloper(), 422);

                $roleId = Role::findByName($role, 'web')->id;

                $membership = OrganizationMembership::query()
                    ->where('organization_id', $organizationId)
                    ->where('user_id', $targetUserId)
                    ->first();

                if ($membership) {
                    abort_unless($membership->is_active, 422);

                    abort_if(
                        $membership->assignedRoles()
                            ->where('role_id', $roleId)
                            ->exists(),
                        422
                    );
                }

                abort_if(
                    AcademyInvitation::query()
                        ->where('organization_id', $organizationId)
                        ->where('target_user_id', $targetUserId)
                        ->where('role', $role)
                        ->whereNull('accepted_at')
                        ->whereNull('revoked_at')
                        ->where('expires_at', '>', now())
                        ->exists(),
                    409
                );

                $invitation = new AcademyInvitation;

                $invitation->forceFill([
                    'organization_id' => $organizationId,
                    'target_user_id' => $targetUserId,
                    'invited_by' => $freshActor->id,
                    'role' => $role,
                    'expires_at' => now()->addDays(7),
                ])->saveOrFail();

                $this->audit->record(
                    module: 'academy_invitation',
                    action: 'created',
                    actor: $freshActor,
                    subject: $invitation,
                    newValues: [
                        'target_user_id' => $targetUserId,
                        'role' => $role,
                        'status' => 'pending',
                        'expires_at' => $invitation->expires_at
                            ->toIso8601String(),
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return $invitation;
            }
        );
    }

    public function revoke(
        User $actor,
        int $organizationId,
        int $invitationId,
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
                $invitationId,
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

                $invitation = AcademyInvitation::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($invitationId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_if($invitation->accepted_at !== null, 422);

                if ($invitation->revoked_at !== null) {
                    return;
                }

                $invitation->forceFill([
                    'revoked_at' => now(),
                ])->saveOrFail();

                $this->audit->record(
                    module: 'academy_invitation',
                    action: 'revoked',
                    actor: $freshActor,
                    subject: $invitation,
                    newValues: ['status' => 'revoked'],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function accept(
        User $actor,
        int $invitationId,
        string $password,
        Request $request
    ): void {
        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->user()?->id === $actor->id
            && $request->hasSession()
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        $candidate = AcademyInvitation::query()
            ->where('target_user_id', $actor->id)
            ->whereKey($invitationId)
            ->firstOrFail();

        DB::transaction(function () use (
            $actor,
            $candidate,
            $password
        ) {
            $organization = Organization::query()
                ->whereKey($candidate->organization_id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $freshActor = User::query()
                ->whereKey($actor->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $freshActor->is_active
                && ! $freshActor->must_change_password
                && ! $freshActor->isDeveloper(),
                403
            );

            if (
                strlen($password) > 72
                || ! Hash::check(
                    $password,
                    $freshActor->password
                )
            ) {
                throw ValidationException::withMessages([
                    'password' => 'Password confirmation failed.',
                ]);
            }

            $invitation = AcademyInvitation::query()
                ->whereKey($candidate->id)
                ->where('organization_id', $organization->id)
                ->where('target_user_id', $freshActor->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($invitation->isPending(), 409);

            abort_unless(
                in_array(
                    $invitation->role,
                    ['owner', 'admin', 'coach'],
                    true
                ),
                422
            );

            // An invitation cannot outlive its issuer's ownership.
            $issuerIsOwner = OrganizationMembership::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $invitation->invited_by)
                ->where('is_active', true)
                ->whereHas('user', fn ($query) => $query
                    ->where('is_active', true)
                    ->where('must_change_password', false))
                ->whereHas(
                    'assignedRoles.role',
                    fn ($query) => $query
                        ->where('name', 'owner')
                        ->where('guard_name', 'web')
                )
                ->exists();

            abort_unless($issuerIsOwner, 403);

            $membership = OrganizationMembership::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $freshActor->id)
                ->lockForUpdate()
                ->first();

            if (! $membership) {
                $membership = new OrganizationMembership;

                $membership->forceFill([
                    'organization_id' => $organization->id,
                    'user_id' => $freshActor->id,
                    'is_active' => true,
                ])->saveOrFail();
            }

            // Acceptance must not reactivate suspended staff.
            abort_unless($membership->is_active, 403);

            $roleId = Role::findByName(
                $invitation->role,
                'web'
            )->id;

            abort_if(
                $membership->assignedRoles()
                    ->where('role_id', $roleId)
                    ->exists(),
                409
            );

            $assignment = new OrganizationUserRole;

            $assignment->forceFill([
                'membership_id' => $membership->id,
                'role_id' => $roleId,
            ])->saveOrFail();

            $invitation->forceFill([
                'accepted_at' => now(),
            ])->saveOrFail();

            // Acceptance is an account-bound operation, not an
            // operation under an existing active academy context.
            $this->audit->record(
                module: 'academy_invitation',
                action: 'accepted',
                actor: $freshActor,
                subject: $invitation,
                newValues: [
                    'target_user_id' => $freshActor->id,
                    'role' => $invitation->role,
                    'status' => 'accepted',
                ],
                organizationId: $organization->id
            );
        }, 3);

        $request->session()->forget([
            config('active-role.session_key'),
            OrganizationContext::SESSION_KEY,
        ]);

        $request->session()->regenerate(true);
    }
}
