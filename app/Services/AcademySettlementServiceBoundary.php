<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class AcademySettlementServiceBoundary
{
    public function __construct(
        private AcademyFinancialModuleBoundary $financial,
        private AcademySettlementAccessPolicy $policy,
        private AcademySettlementRecordBoundary $records
    ) {}

    public function assertLocked(
        int $organizationId,
        string $operation,
        int $recordId
    ): void {
        if (
            ! config('academy-modules.enforcement_enabled', false)
            || ! config(
                'academy-modules.settlement_integration_enabled',
                false
            )
        ) {
            $this->financial->assertLocked($organizationId);

            return;
        }

        abort_unless(
            config('organization.authorization_enabled', false)
            && DB::transactionLevel() > 0
            && $organizationId > 0
            && $recordId > 0,
            403
        );

        $organization = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($organization, 403);

        $mode = $this->policy->mode(
            $organizationId,
            'finance'
        );

        if ($mode === AcademySettlementAccessPolicy::OPERATIONAL) {
            $this->financial->assertLocked($organizationId);

            return;
        }

        abort_unless(
            $mode === AcademySettlementAccessPolicy::SETTLEMENT_ONLY,
            403
        );

        $this->records->assertExistingLocked(
            $organizationId,
            $operation,
            $recordId
        );
    }
}
