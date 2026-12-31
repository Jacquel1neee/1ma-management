<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AcademyEarnedPayrollBoundary
{
    public function __construct(
        private AcademyFinancialModuleBoundary $financial,
        private AcademySettlementAccessPolicy $policy
    ) {}

    /**
     * Lifecycle boundary for the dedicated earned payroll
     * generation service only.
     *
     * Actor authorization, approved teaching eligibility,
     * recipient eligibility and duplicate reservation checks
     * remain the responsibility of the payroll service.
     */
    public function assertLocked(int $organizationId): void
    {
        if (
            ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
        ) {
            $this->financial->assertLocked(
                $organizationId,
                ['finance', 'payroll']
            );

            return;
        }

        abort_unless(
            config('organization.authorization_enabled', false)
            && $organizationId > 0
            && DB::transactionLevel() > 0,
            403
        );

        abort_unless(
            Schema::hasTable('organizations')
            && Schema::hasTable('academy_module_revisions'),
            503
        );

        $organization = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($organization, 403);

        $finance = $this->policy->mode(
            $organizationId,
            'finance'
        );

        $payroll = $this->policy->mode(
            $organizationId,
            'payroll'
        );

        if (
            $finance === AcademySettlementAccessPolicy::OPERATIONAL
            && $payroll === AcademySettlementAccessPolicy::OPERATIONAL
        ) {
            $this->financial->assertLocked(
                $organizationId,
                ['finance', 'payroll']
            );

            return;
        }

        foreach ([$finance, $payroll] as $mode) {
            abort_unless(
                $this->policy->permitsOperationClass(
                    $mode,
                    AcademySettlementAccessPolicy::GENERATE_EARNED_PAYROLL
                ),
                403
            );
        }

        foreach ([
            'academy_class_sessions',
            'academy_teaching_records',
            'academy_coach_profiles',
            'academy_payroll_settlement_items',
            'academy_payroll_obligation_items',
            'academy_outgoing_obligations',
            'academy_outgoing_payments',
        ] as $table) {
            abort_unless(
                Schema::hasTable($table),
                503
            );
        }
    }
}
