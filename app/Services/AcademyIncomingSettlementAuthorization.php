<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AcademyIncomingSettlementAuthorization
{
    public function __construct(
        private AcademyFinanceAuthorization $finance,
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transactions,
        private AcademySettlementAccessPolicy $policy,
        private AcademySettlementRecordBoundary $records
    ) {}

    private function context(
        Request $request
    ): array {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            $role === 'owner'
            && config('organization.authorization_enabled', false)
            && config('academy-modules.enforcement_enabled', false)
            && config('academy-modules.settlement_integration_enabled', false),
            403
        );

        abort_unless(
            $this->policy->mode(
                (int) $organizationId,
                'finance'
            ) === AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            403
        );

        abort_unless(
            Schema::hasTable('academy_membership_plans')
            && Schema::hasTable('academy_invoices')
            && Schema::hasColumn(
                'academy_student_memberships',
                'billing_anchor_on'
            )
            && Schema::hasTable('academy_payment_submissions'),
            503
        );

        return [$actor, (int) $organizationId];
    }

    /**
     * Actor context for retry authorization only.
     *
     * The retry service must still lock and validate
     * the original submission and designated recipient.
     */
    public function retryContext(
        Request $request
    ): array {
        return $this->receiptContext($request);
    }

    /**
     * Authorize the incoming receipt workspace.
     *
     * This context does not authorize a specific financial record.
     * Receipt writes must still use writeReceipt().
     */
    public function receiptContext(
        Request $request
    ): array {
        if (
            ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
        ) {
            return $this->finance->context($request);
        }

        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless($role === 'owner', 403);

        if (
            $this->policy->mode(
                (int) $organizationId,
                'finance'
            ) === AcademySettlementAccessPolicy::OPERATIONAL
        ) {
            return $this->finance->context($request);
        }

        return $this->context($request);
    }

    public function writeReceipt(
        Request $request,
        int $submittedOrganizationId,
        int $submissionId,
        Closure $operation
    ): mixed {
        if (
            ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
        ) {
            return $this->finance->write(
                $request,
                $submittedOrganizationId,
                $operation
            );
        }

        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            $role === 'owner'
            && (int) $organizationId === $submittedOrganizationId,
            403
        );

        if (
            $this->policy->mode(
                (int) $organizationId,
                'finance'
            ) === AcademySettlementAccessPolicy::OPERATIONAL
        ) {
            return $this->finance->write(
                $request,
                $submittedOrganizationId,
                $operation
            );
        }

        [$actor, $organizationId] =
            $this->context($request);

        abort_unless(
            $organizationId === $submittedOrganizationId
            && $submissionId > 0,
            403
        );

        return $this->transactions->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $request,
                $organizationId,
                $submissionId,
                $operation
            ) {
                [$currentActor, $currentOrganizationId] =
                    $this->context($request);

                abort_unless(
                    $currentOrganizationId === $organizationId
                    && (int) $organization->id === $organizationId
                    && $currentActor->getKey() === $freshActor->getKey()
                    && DB::transactionLevel() > 0,
                    403
                );

                $submission = DB::table('academy_payment_submissions')
                    ->where('organization_id', $organizationId)
                    ->where('id', $submissionId)
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $submission
                    && (int) $submission->recipient_user_id
                        === (int) $freshActor->id
                    && (int) $submission->submitted_by
                        !== (int) $freshActor->id,
                    403
                );

                $this->records->assertExistingLocked(
                    $organizationId,
                    $submission->status === 'disputed'
                        ? AcademySettlementAccessPolicy::RECONCILE_INCOMING
                        : AcademySettlementAccessPolicy::REVIEW_INCOMING,
                    $submissionId
                );

                return $operation(
                    $organization,
                    $freshActor
                );
            }
        );
    }
}
