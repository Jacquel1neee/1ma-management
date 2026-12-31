<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PlatformOwnerInvitation
{
    public function __construct(
        private PlatformAcademyPreflight $preflight
    ) {}

    private function authorize(
        Request $request,
        #[\SensitiveParameter] string $password
    ): User {
        $actor = $this->preflight->authorize($request);

        $fresh = User::query()
            ->whereKey($actor->getKey())
            ->lockForUpdate()
            ->first();

        abort_unless(
            $fresh
            && $this->preflight->authorize($request)->is($fresh),
            403
        );

        abort_unless(
            $password !== ''
            && strlen($password) <= 72
            && Hash::check($password, $fresh->password),
            403
        );

        return $fresh;
    }

    private function pendingSetup(
        string $setupUuid,
        User $actor
    ): object {
        abort_unless(Str::isUuid($setupUuid), 404);

        $setup = DB::table('platform_academy_setups')
            ->where('uuid', $setupUuid)
            ->lockForUpdate()
            ->first();

        abort_unless($setup, 404);

        abort_unless(
            (int) $setup->created_by === (int) $actor->id,
            403
        );

        abort_unless(
            $setup->status === 'pending_owner'
            && $setup->activated_at === null,
            409
        );

        $organization = DB::table('organizations')
            ->where('id', $setup->organization_id)
            ->lockForUpdate()
            ->first();

        abort_unless(
            $organization && ! $organization->is_active,
            409
        );

        abort_unless(
            DB::table('student_prefix_registry')
                ->where(
                    'organization_id',
                    $setup->organization_id
                )
                ->where(
                    'prefix',
                    $organization->student_code_prefix
                )
                ->exists(),
            409
        );

        abort_if(
            DB::table('organization_memberships')
                ->where(
                    'organization_id',
                    $setup->organization_id
                )
                ->exists(),
            409
        );

        return $setup;
    }

    public function issue(
        Request $request,
        string $setupUuid,
        #[\SensitiveParameter] string $password
    ): array {
        $this->preflight->authorize($request);

        abort_unless(
            Schema::hasTable('platform_owner_invitations'),
            503
        );

        return DB::transaction(function () use (
            $request,
            $setupUuid,
            $password
        ) {
            $actor = $this->authorize(
                $request,
                $password
            );

            $setup = $this->pendingSetup(
                $setupUuid,
                $actor
            );

            $email = Crypt::decryptString(
                $setup->owner_email_encrypted
            );

            abort_unless(
                filter_var($email, FILTER_VALIDATE_EMAIL)
                && strcasecmp($email, $actor->email) !== 0,
                409
            );

            $target = User::query()
                ->whereRaw('LOWER(email) = ?', [
                    Str::lower($email),
                ])
                ->lockForUpdate()
                ->get();

            abort_if($target->count() > 1, 409);

            if ($target->isNotEmpty()) {
                $account = $target->first();

                abort_unless(
                    $account->is_active
                    && ! $account->must_change_password
                    && ! $account->isDeveloper()
                    && ! $account->is($actor),
                    409
                );
            }

            $previousInvitations = DB::table('platform_owner_invitations')
                ->where('setup_id', $setup->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->pluck('uuid');

            $now = now();

            DB::table('platform_owner_invitations')
                ->where('setup_id', $setup->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $now,
                    'revoked_by' => $actor->id,
                    'updated_at' => $now,
                ]);

            foreach ($previousInvitations as $previousUuid) {
                app(PlatformProvisioningAudit::class)->record(
                    $actor,
                    'owner_invitation_revoked',
                    (int) $setup->organization_id,
                    $setup->uuid,
                    $previousUuid
                );
            }

            $token = bin2hex(random_bytes(32));

            $uuid = (string) Str::uuid();

            $expires = $now->copy()->addHours(48);

            DB::table('platform_owner_invitations')->insert([
                'uuid' => $uuid,
                'setup_id' => $setup->id,
                'issued_by' => $actor->id,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expires,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            app(PlatformProvisioningAudit::class)->record(
                $actor,
                $previousInvitations->isEmpty()
                    ? 'owner_invitation_issued'
                    : 'owner_invitation_reissued',
                (int) $setup->organization_id,
                $setup->uuid,
                $uuid
            );

            return [
                'invitation_uuid' => $uuid,
                'token' => $token,
                'expires_at' => $expires->toIso8601String(),
            ];
        });
    }

    public function revoke(
        Request $request,
        string $setupUuid,
        string $invitationUuid,
        #[\SensitiveParameter] string $password
    ): void {
        $this->preflight->authorize($request);

        abort_unless(
            Schema::hasTable('platform_owner_invitations'),
            503
        );

        DB::transaction(function () use (
            $request,
            $setupUuid,
            $invitationUuid,
            $password
        ) {
            $actor = $this->authorize(
                $request,
                $password
            );

            $setup = $this->pendingSetup(
                $setupUuid,
                $actor
            );

            abort_unless(
                Str::isUuid($invitationUuid),
                404
            );

            $invitation = DB::table(
                'platform_owner_invitations'
            )
                ->where('setup_id', $setup->id)
                ->where('uuid', $invitationUuid)
                ->lockForUpdate()
                ->first();

            abort_unless($invitation, 404);

            abort_unless(
                $invitation->accepted_at === null,
                409
            );

            if ($invitation->revoked_at !== null) {
                return;
            }

            DB::table('platform_owner_invitations')
                ->where('id', $invitation->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update([
                    'revoked_by' => $actor->id,
                    'revoked_at' => now(),
                    'updated_at' => now(),
                ]);

            app(PlatformProvisioningAudit::class)->record(
                $actor,
                'owner_invitation_revoked',
                (int) $setup->organization_id,
                $setup->uuid,
                $invitation->uuid
            );
        });
    }
}
