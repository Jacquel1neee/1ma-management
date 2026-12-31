<?php

namespace App\Services;

use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use Spatie\Permission\Models\Role;

class PlatformOwnerActivation
{
    public function __construct(
        private PlatformDeveloperAuthorization $developers
    ) {}

    public function accept(
        Request $request,
        string $invitationUuid,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password
    ): array {
        abort_unless(
            config('provisioning.enabled', false) === true
            && config('organization.authorization_enabled', false),
            404
        );

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->attributes->get('platform_active') !== true,
            403
        );

        abort_unless(
            Str::isUuid($invitationUuid)
            && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1,
            404
        );

        $actorId = (int) $request->user()->getKey();

        $identity = DB::table('platform_owner_invitations')
            ->where('uuid', $invitationUuid)
            ->first(['id', 'setup_id', 'issued_by']);

        abort_unless($identity, 404);

        $result = DB::transaction(function () use (
            $identity,
            $invitationUuid,
            $actorId,
            $token,
            $password
        ) {
            $issuer = User::query()
                ->whereKey($identity->issued_by)
                ->lockForUpdate()
                ->first();

            $allowed = config(
                'provisioning.authorized_user_ids',
                []
            );

            abort_unless(
                $issuer
                && is_array($allowed)
                && $this->developers->eligible($issuer)
                && in_array((int) $issuer->id, $allowed, true),
                403
            );

            $setup = DB::table('platform_academy_setups')
                ->where('id', $identity->setup_id)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $setup
                && (int) $setup->created_by === (int) $issuer->id,
                403
            );

            $organization = DB::table('organizations')
                ->where('id', $setup->organization_id)
                ->lockForUpdate()
                ->first();

            abort_unless($organization, 404);

            $invitation = DB::table('platform_owner_invitations')
                ->where('id', $identity->id)
                ->where('uuid', $invitationUuid)
                ->where('setup_id', $setup->id)
                ->where('issued_by', $issuer->id)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $invitation
                && hash_equals(
                    $invitation->token_hash,
                    hash('sha256', $token)
                ),
                404
            );

            abort_unless(
                $invitation->accepted_at === null
                && $invitation->revoked_at === null
                && CarbonImmutable::parse(
                    $invitation->expires_at
                )->isFuture(),
                410
            );

            abort_unless(
                $setup->status === 'pending_owner'
                && $setup->activated_at === null
                && ! $organization->is_active,
                409
            );

            $actor = User::query()
                ->whereKey($actorId)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $actor
                && $actor->isActive()
                && ! $actor->must_change_password
                && ! $actor->isDeveloper()
                && $actor->email_verified_at !== null
                && (int) $actor->id !== (int) $issuer->id,
                403
            );

            $targetEmail = Crypt::decryptString(
                $setup->owner_email_encrypted
            );

            abort_unless(
                Str::lower(trim($targetEmail))
                    === Str::lower(trim($actor->email)),
                403
            );

            abort_unless(
                User::query()
                    ->whereRaw('LOWER(email) = ?', [
                        Str::lower(trim($targetEmail)),
                    ])
                    ->count() === 1,
                403
            );

            abort_unless(
                $password !== ''
                && strlen($password) <= 72
                && Hash::check($password, $actor->password),
                403
            );

            $org = (int) $organization->id;

            abort_unless(
                DB::table('student_prefix_registry')
                    ->where('organization_id', $org)
                    ->where(
                        'prefix',
                        $organization->student_code_prefix
                    )
                    ->lockForUpdate()
                    ->first(),
                409
            );

            abort_if(
                DB::table('organization_memberships')
                    ->where('organization_id', $org)
                    ->exists(),
                409
            );

            $role = Role::findByName('owner', 'web');

            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $org,
                'user_id' => $actor->id,
                'is_active' => true,
            ])->saveOrFail();

            $assignment = new OrganizationUserRole;

            $assignment->forceFill([
                'membership_id' => $membership->id,
                'role_id' => $role->id,
            ])->saveOrFail();

            $now = now();

            $accepted = DB::table('platform_owner_invitations')
                ->where('id', $invitation->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', $now)
                ->update([
                    'accepted_at' => $now,
                    'accepted_by' => $actor->id,
                    'updated_at' => $now,
                ]);

            if ($accepted !== 1) {
                throw new LogicException(
                    'Invitation is no longer available.'
                );
            }

            DB::table('platform_owner_invitations')
                ->where('setup_id', $setup->id)
                ->where('id', '!=', $invitation->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $now,
                    'updated_at' => $now,
                ]);

            $activated = DB::table('organizations')
                ->where('id', $org)
                ->where('is_active', false)
                ->update([
                    'is_active' => true,
                    'updated_at' => $now,
                ]);

            if ($activated !== 1) {
                throw new LogicException(
                    'Organization activation failed.'
                );
            }

            $completed = DB::table('platform_academy_setups')
                ->where('id', $setup->id)
                ->where('status', 'pending_owner')
                ->whereNull('activated_at')
                ->update([
                    'status' => 'active',
                    'activated_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($completed !== 1) {
                throw new LogicException(
                    'Academy setup completion failed.'
                );
            }

            app(PlatformProvisioningAudit::class)->record(
                $actor,
                'owner_activated',
                $org,
                $setup->uuid,
                $invitation->uuid
            );

            return [
                'organization_id' => $org,
                'membership_id' => (int) $membership->id,
                'status' => 'active',
            ];
        }, 3);

        $request->session()->forget([
            config('active-role.session_key'),
            OrganizationContext::SESSION_KEY,
        ]);

        $request->session()->regenerate(true);

        return $result;
    }
}
