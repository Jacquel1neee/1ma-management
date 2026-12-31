<?php

namespace Tests\Feature\Authorization;

use App\Services\AcademyModuleFinancialProtection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AcademyModuleFinancialSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            config('database.default')
        );

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        $this->assertSame(
            0,
            DB::connection()->transactionLevel()
        );

        foreach (DB::select('PRAGMA database_list') as $database) {
            $this->assertSame('', $database->file);
        }

        $this->artisan('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->assertSuccessful();
    }

    private function guard(): AcademyModuleFinancialProtection
    {
        return app(AcademyModuleFinancialProtection::class);
    }

    public function test_all_protected_tables_exist_in_real_schema(): void
    {
        $tables = [];

        foreach ($this->guard()->protectedTables() as $group) {
            $tables = array_merge($tables, $group);
        }

        foreach (array_unique($tables) as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "Missing real financial table: {$table}"
            );

            $this->assertTrue(
                Schema::hasColumn($table, 'organization_id'),
                "Missing tenant scope: {$table}"
            );
        }
    }

    public function test_empty_real_financial_schema_allows_removal(): void
    {
        foreach (
            $this->guard()->protectedTables() as $module => $tables
        ) {
            foreach ($tables as $table) {
                $this->assertSame(
                    0,
                    DB::table($table)
                        ->where('organization_id', 999999)
                        ->count()
                );
            }

            $this->guard()->assertRemovalAllowed(
                999999,
                [$module],
                []
            );
        }

        $this->assertTrue(true);
    }

    public function test_real_incoming_lifecycle_schema_is_available(): void
    {
        $this->assertTrue(
            Schema::hasColumns('academy_invoices', [
                'id',
                'organization_id',
                'status',
                'currency',
                'total_minor',
            ])
        );

        $this->assertTrue(
            Schema::hasColumns('academy_payment_submissions', [
                'organization_id',
                'invoice_id',
                'status',
                'amount_minor',
                'recipient_user_id',
                'submitted_by',
            ])
        );

        $this->assertTrue(
            Schema::hasColumns('academy_payment_allocations', [
                'organization_id',
                'invoice_id',
                'payment_id',
                'amount_minor',
            ])
        );
    }

    public function test_real_outgoing_lifecycle_schema_is_available(): void
    {
        $this->assertTrue(
            Schema::hasColumns('academy_outgoing_obligations', [
                'id',
                'organization_id',
                'status',
                'currency',
            ])
        );

        $this->assertTrue(
            Schema::hasColumns('academy_outgoing_submissions', [
                'organization_id',
                'obligation_id',
                'status',
                'recipient_user_id',
                'payer_user_id',
                'amount_minor',
            ])
        );
    }

    public function test_missing_real_financial_schema_fails_closed(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            Schema::drop('academy_invoices');

            $this->expectException(ValidationException::class);

            $this->guard()->assertRemovalAllowed(
                1,
                ['finance'],
                []
            );
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function test_no_removal_does_not_require_financial_schema(): void
    {
        $this->guard()->assertRemovalAllowed(
            1,
            ['finance'],
            ['finance', 'website']
        );

        $this->assertTrue(true);
    }
}
