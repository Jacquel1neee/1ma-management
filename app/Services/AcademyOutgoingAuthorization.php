<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\ReceivingBankAccount;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AcademyOutgoingAuthorization
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transaction
    ) {}

    public function context(Request $request): array
    {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            Schema::hasTable('academy_outgoing_obligations')
            && Schema::hasTable('academy_outgoing_submissions')
            && Schema::hasTable('academy_outgoing_payments')
            && Schema::hasTable('academy_outgoing_receipt_events'),
            503
        );

        return [$actor, (int) $organizationId, $role];
    }

    public function owner(
        Request $request,
        int $organizationId
    ): array {
        [$actor, $currentOrganization, $role] =
            $this->context($request);

        abort_unless(
            $role === 'owner'
            && $currentOrganization === $organizationId,
            403
        );

        return [$actor, $currentOrganization, $role];
    }

    public function ownerWrite(
        Request $request,
        int $organizationId,
        Closure $operation
    ): mixed {
        [$actor] = $this->owner(
            $request,
            $organizationId
        );

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $organizationId,
                $operation
            ) {
                [$currentActor] = $this->owner(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $organization->id === $organizationId
                    && (int) $fresh->id === (int) $currentActor->id,
                    403
                );

                return $operation($organization, $fresh);
            }
        );
    }

    public function eligibleRecipient(
        int $organizationId,
        int $recipientId
    ): User {
        $recipient = User::query()
            ->whereKey($recipientId)
            ->lockForUpdate()
            ->first();

        abort_unless(
            $recipient
            && $recipient->is_active
            && ! $recipient->must_change_password
            && ! $recipient->isDeveloper(),
            403
        );

        $membership = DB::table('organization_memberships')
            ->where('organization_id', $organizationId)
            ->where('user_id', $recipientId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($membership, 403);

        $eligible = DB::table('organization_user_roles as assigned')
            ->join('roles', 'roles.id', '=', 'assigned.role_id')
            ->where('assigned.membership_id', $membership->id)
            ->where('roles.guard_name', 'web')
            ->whereIn('roles.name', ['owner', 'admin', 'coach'])
            ->exists();

        abort_unless($eligible, 403);

        return $recipient;
    }

    public function receivingAccount(
        int $organizationId,
        int $recipientId,
        int $accountId
    ): ReceivingBankAccount {
        $account = ReceivingBankAccount::query()
            ->where('organization_id', $organizationId)
            ->where('recipient_user_id', $recipientId)
            ->where('is_active', true)
            ->whereKey($accountId)
            ->lockForUpdate()
            ->first();

        abort_unless($account, 403);

        return $account;
    }

    public function recipient(
        Request $request,
        int $organizationId,
        int $recipientId,
        int $payerId
    ): User {
        [$actor, $currentOrganization] =
            $this->context($request);

        abort_unless(
            $currentOrganization === $organizationId
            && (int) $actor->id === $recipientId
            && $recipientId !== $payerId,
            403
        );

        return $this->eligibleRecipient(
            $organizationId,
            $recipientId
        );
    }
}
