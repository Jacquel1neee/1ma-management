<?php

namespace Tests\Feature\Authorization;

use App\Services\AcademyModuleFinancialProtection;
use App\Services\AcademyModuleRoutes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AcademyModuleFinancialProtectionTest extends TestCase
{
    private function guard(): AcademyModuleFinancialProtection
    {
        return app(AcademyModuleFinancialProtection::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        $tables = [];

        foreach ($this->guard()->protectedTables() as $group) {
            $tables = array_merge($tables, $group);
        }

        foreach (array_unique($tables) as $table) {
            Schema::create($table, function (Blueprint $blueprint) {
                $blueprint->id();
                $blueprint->unsignedBigInteger('organization_id');
                $blueprint->string('status')->nullable();
            });
        }
    }

    private function record(
        string $table,
        int $organizationId = 1,
        string $status = 'pending'
    ): void {
        DB::table($table)->insert([
            'organization_id' => $organizationId,
            'status' => $status,
        ]);
    }

    public function test_attendance_history_requires_attendance_not_payroll(): void
    {
        $this->assertSame(
            ['attendance'],
            app(AcademyModuleRoutes::class)
                ->modulesForRoute('academy.operations.history')
        );
    }

    public function test_payroll_routes_remain_payroll_protected(): void
    {
        $routes = app(AcademyModuleRoutes::class);

        $this->assertSame(
            ['payroll'],
            $routes->modulesForRoute('academy.operations.payroll')
        );

        $this->assertSame(
            ['payroll'],
            $routes->modulesForRoute('academy.operations.settle')
        );
    }

    public function test_empty_financial_records_allow_removal(): void
    {
        $this->guard()->assertRemovalAllowed(
            1,
            ['finance'],
            []
        );

        $this->assertTrue(true);
    }

    public function test_existing_invoice_blocks_finance_removal(): void
    {
        $this->record('academy_invoices');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance'],
            []
        );
    }

    public function test_pending_incoming_proof_blocks_removal(): void
    {
        $this->record('academy_payment_submissions');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance'],
            []
        );
    }

    public function test_existing_outgoing_obligation_blocks_payroll_removal(): void
    {
        $this->record('academy_outgoing_obligations');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['payroll'],
            []
        );
    }

    public function test_pending_outgoing_proof_blocks_finance_removal(): void
    {
        $this->record('academy_outgoing_submissions');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance'],
            []
        );
    }

    public function test_equipment_order_blocks_equipment_removal(): void
    {
        $this->record('academy_equipment_orders');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['equipment'],
            []
        );
    }

    public function test_existing_invoice_blocks_member_portal_removal(): void
    {
        $this->record('academy_invoices');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['member_portal'],
            []
        );
    }

    public function test_other_academy_records_do_not_block_removal(): void
    {
        $this->record('academy_invoices', 2);
        $this->record('academy_outgoing_obligations', 2);

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance', 'payroll'],
            []
        );

        $this->assertSame(
            1,
            DB::table('academy_invoices')
                ->where('organization_id', 2)
                ->count()
        );
    }

    public function test_adding_module_does_not_trigger_removal_guard(): void
    {
        $this->record('academy_invoices');

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance'],
            ['finance', 'equipment']
        );

        $this->assertSame(
            1,
            DB::table('academy_invoices')->count()
        );
    }

    public function test_historical_records_remain_protected(): void
    {
        $this->record('academy_payments', 1, 'confirmed');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['finance'],
                []
            );

            $this->fail('Historical records were not protected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_payments')->count()
        );
    }

    public function test_missing_financial_schema_fails_closed(): void
    {
        Schema::drop('academy_invoices');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance'],
            []
        );
    }

    public function test_invalid_academy_context_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            0,
            ['finance'],
            []
        );
    }

    public function test_unrelated_module_removal_remains_available(): void
    {
        $this->record('academy_invoices');

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance', 'website'],
            ['finance']
        );

        $this->assertSame(
            1,
            DB::table('academy_invoices')->count()
        );
    }

    public function test_pending_teaching_blocks_teaching_removal(): void
    {
        $this->record('academy_teaching_records', 1, 'pending');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['teaching'],
                []
            );

            $this->fail('Protected payroll record was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', 1)
                ->count()
        );
    }

    public function test_approved_teaching_blocks_payroll_removal(): void
    {
        $this->record('academy_teaching_records', 1, 'approved');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['payroll'],
                []
            );

            $this->fail('Protected payroll record was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', 1)
                ->count()
        );
    }

    public function test_approved_teaching_blocks_finance_removal(): void
    {
        $this->record('academy_teaching_records', 1, 'approved');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['finance'],
                []
            );

            $this->fail('Protected payroll record was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', 1)
                ->count()
        );
    }

    public function test_teaching_history_blocks_coaching_removal(): void
    {
        $this->record('academy_teaching_records', 1, 'approved');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['coaching'],
                []
            );

            $this->fail('Protected payroll record was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', 1)
                ->count()
        );
    }

    public function test_payroll_item_blocks_payroll_removal(): void
    {
        $this->record('academy_payroll_obligation_items', 1, 'pending');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['payroll'],
                []
            );

            $this->fail('Protected payroll record was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_payroll_obligation_items')
                ->where('organization_id', 1)
                ->count()
        );
    }

    public function test_payroll_item_blocks_finance_removal(): void
    {
        $this->record('academy_payroll_obligation_items', 1, 'pending');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['finance'],
                []
            );

            $this->fail('Protected payroll record was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_payroll_obligation_items')
                ->where('organization_id', 1)
                ->count()
        );
    }

    public function test_legacy_settlement_blocks_payroll_removal(): void
    {
        $this->record('academy_payroll_settlement_items', 1, 'confirmed');

        try {
            $this->guard()->assertRemovalAllowed(
                1,
                ['payroll'],
                []
            );

            $this->fail('Protected payroll record was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'modules',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            DB::table('academy_payroll_settlement_items')
                ->where('organization_id', 1)
                ->count()
        );
    }

    public function test_other_academy_payroll_records_do_not_block_removal(): void
    {
        $this->record('academy_teaching_records', 2, 'approved');
        $this->record('academy_payroll_obligation_items', 2);
        $this->record('academy_payroll_settlement_items', 2);

        $this->guard()->assertRemovalAllowed(
            1,
            ['finance', 'payroll', 'teaching', 'coaching'],
            []
        );

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')
                ->where('organization_id', 2)
                ->count()
        );
    }

    public function test_missing_teaching_schema_blocks_payroll_removal(): void
    {
        Schema::drop('academy_teaching_records');

        $this->expectException(ValidationException::class);

        $this->guard()->assertRemovalAllowed(
            1,
            ['payroll'],
            []
        );
    }

    public function test_payroll_history_does_not_block_unrelated_module_removal(): void
    {
        $this->record('academy_teaching_records', 1, 'approved');

        $this->guard()->assertRemovalAllowed(
            1,
            ['payroll', 'website'],
            ['payroll']
        );

        $this->assertSame(
            1,
            DB::table('academy_teaching_records')->count()
        );
    }
}
