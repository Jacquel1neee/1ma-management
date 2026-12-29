<?php

namespace Tests\Feature;

use App\Models\AcademyPayrollObligationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AcademyPayrollObligationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payroll_obligation_schema_exists(): void
    {
        $this->assertTrue(
            Schema::hasColumns(
                'academy_payroll_obligation_items',
                [
                    'organization_id',
                    'obligation_id',
                    'class_session_id',
                    'amount_minor',
                ]
            )
        );
    }

    public function test_payroll_class_cannot_be_reserved_twice(): void
    {
        $indexes = collect(
            Schema::getIndexes(
                'academy_payroll_obligation_items'
            )
        );

        $this->assertTrue(
            $indexes->contains(
                fn ($index) => $index['unique']
                    && $index['columns'] === [
                        'organization_id',
                        'class_session_id',
                    ]
            )
        );
    }

    public function test_payroll_obligation_uses_composite_tenant_keys(): void
    {
        $keys = collect(
            Schema::getForeignKeys(
                'academy_payroll_obligation_items'
            )
        );

        foreach ([
            'obligation_id' => 'academy_outgoing_obligations',
            'class_session_id' => 'academy_class_sessions',
        ] as $column => $table) {
            $this->assertTrue(
                $keys->contains(
                    fn ($key) => $key['foreign_table'] === $table
                        && $key['columns'] === [
                            'organization_id',
                            $column,
                        ]
                        && $key['foreign_columns'] === [
                            'organization_id',
                            'id',
                        ]
                )
            );
        }
    }

    public function test_payroll_items_protect_mass_assignment(): void
    {
        $item = new AcademyPayrollObligationItem;

        $this->assertSame(['*'], $item->getGuarded());
    }

    public function test_payroll_amount_uses_integer_minor_units(): void
    {
        $item = new AcademyPayrollObligationItem;

        $item->forceFill([
            'amount_minor' => '5000',
        ]);

        $this->assertSame(5000, $item->amount_minor);
    }

    public function test_legacy_payroll_history_remains_available(): void
    {
        $this->assertTrue(
            Schema::hasTable('academy_payroll_settlements')
        );

        $this->assertTrue(
            Schema::hasTable('academy_payroll_settlement_items')
        );
    }
}
