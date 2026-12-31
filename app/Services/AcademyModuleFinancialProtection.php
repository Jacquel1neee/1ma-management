<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AcademyModuleFinancialProtection
{
    /**
     * Conservative staged protection.
     *
     * Existing records must not become inaccessible through
     * module removal before historical access and settlement
     * workflows are independently supported.
     */
    public function protectedTables(): array
    {
        $incoming = [
            'academy_invoices',
            'academy_payment_submissions',
            'academy_payments',
            'academy_payment_allocations',
        ];

        $outgoing = [
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
        ];

        $payroll = array_merge($outgoing, [
            'academy_teaching_records',
            'academy_payroll_obligation_items',
            'academy_payroll_settlement_items',
        ]);

        return [
            'finance' => array_merge($incoming, $payroll),
            'payroll' => $payroll,
            'teaching' => $payroll,
            'coaching' => $payroll,
            'membership' => $incoming,
            'grading' => $incoming,
            'competitions' => $incoming,
            'equipment' => array_merge($incoming, [
                'academy_equipment_orders',
            ]),
            'member_portal' => array_merge($incoming, [
                'academy_equipment_orders',
            ]),
            'students' => array_merge($incoming, [
                'academy_equipment_orders',
            ]),
        ];
    }

    public function assertRemovalAllowed(
        int $organizationId,
        array $before,
        array $after
    ): void {
        if ($organizationId <= 0) {
            throw ValidationException::withMessages([
                'modules' => 'Invalid academy context.',
            ]);
        }

        $removed = array_diff($before, $after);

        $protected = $this->protectedTables();

        foreach ($removed as $module) {
            foreach ($protected[$module] ?? [] as $table) {
                // An incomplete financial schema is not proof
                // that an academy has no financial obligations.
                if (
                    ! Schema::hasTable($table)
                    || ! Schema::hasColumn(
                        $table,
                        'organization_id'
                    )
                ) {
                    throw ValidationException::withMessages([
                        'modules' => 'Financial safety verification is unavailable.',
                    ]);
                }

                if (
                    DB::table($table)
                        ->where(
                            'organization_id',
                            $organizationId
                        )
                        ->exists()
                ) {
                    // Do not disclose amounts, identities,
                    // payment references or salary details.
                    throw ValidationException::withMessages([
                        'modules' => 'Module removal is blocked by existing protected records.',
                    ]);
                }
            }
        }
    }
}
