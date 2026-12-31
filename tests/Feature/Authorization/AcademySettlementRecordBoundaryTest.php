<?php

namespace Tests\Feature\Authorization;

use App\Services\AcademySettlementAccessPolicy as Policy;
use App\Services\AcademySettlementRecordBoundary as Boundary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AcademySettlementRecordBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        foreach (DB::select('PRAGMA database_list') as $database) {
            $this->assertSame('', $database->file);
        }

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active');
        });

        Schema::create('academy_module_revisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedInteger('version');
            $table->text('enabled_modules');
        });

        foreach ([
            'academy_invoices',
            'academy_outgoing_obligations',
        ] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->string('status');
                $table->string('currency');
                $table->integer('total_minor');

                if ($name === 'academy_outgoing_obligations') {
                    $table->unsignedBigInteger('recipient_user_id');
                }
            });
        }

        foreach ([
            'academy_payment_submissions',
            'academy_outgoing_submissions',
        ] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->string('status');
                $table->string('currency');
                $table->integer('amount_minor');
                $table->unsignedBigInteger('recipient_user_id');

                if ($name === 'academy_payment_submissions') {
                    $table->unsignedBigInteger('invoice_id');
                    $table->unsignedBigInteger('submitted_by');
                } else {
                    $table->unsignedBigInteger('obligation_id');
                    $table->unsignedBigInteger('payer_user_id');
                }
            });
        }

        DB::table('organizations')->insert([
            ['id' => 101, 'is_active' => true],
            ['id' => 202, 'is_active' => true],
            ['id' => 303, 'is_active' => false],
            ['id' => 404, 'is_active' => true],
        ]);

        foreach ([101, 202, 303] as $organizationId) {
            DB::table('academy_module_revisions')->insert([
                'organization_id' => $organizationId,
                'version' => 1,
                'enabled_modules' => json_encode(
                    ['students'],
                    JSON_THROW_ON_ERROR
                ),
            ]);
        }

        config([
            'organization.authorization_enabled' => true,
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
        ]);

        $this->invoice(1, 101);
        $this->invoice(2, 202);
        $this->obligation(1, 101);
        $this->obligation(2, 202);
        $this->incoming(1, 101, 1);
        $this->outgoing(1, 101, 1);
    }

    private function invoice(
        int $id,
        int $organizationId,
        array $overrides = []
    ): void {
        DB::table('academy_invoices')->insert(array_merge([
            'id' => $id,
            'organization_id' => $organizationId,
            'status' => 'issued',
            'currency' => 'MYR',
            'total_minor' => 18000,
        ], $overrides));
    }

    private function obligation(
        int $id,
        int $organizationId,
        array $overrides = []
    ): void {
        DB::table('academy_outgoing_obligations')->insert(array_merge([
            'id' => $id,
            'organization_id' => $organizationId,
            'status' => 'issued',
            'currency' => 'MYR',
            'total_minor' => 20000,
            'recipient_user_id' => 20,
        ], $overrides));
    }

    private function incoming(
        int $id,
        int $organizationId,
        int $invoiceId,
        array $overrides = []
    ): void {
        DB::table('academy_payment_submissions')->insert(array_merge([
            'id' => $id,
            'organization_id' => $organizationId,
            'invoice_id' => $invoiceId,
            'status' => 'pending',
            'currency' => 'MYR',
            'amount_minor' => 2000,
            'recipient_user_id' => 10,
            'submitted_by' => 30,
        ], $overrides));
    }

    private function outgoing(
        int $id,
        int $organizationId,
        int $obligationId,
        array $overrides = []
    ): void {
        DB::table('academy_outgoing_submissions')->insert(array_merge([
            'id' => $id,
            'organization_id' => $organizationId,
            'obligation_id' => $obligationId,
            'status' => 'pending',
            'currency' => 'MYR',
            'amount_minor' => 10000,
            'recipient_user_id' => 20,
            'payer_user_id' => 10,
        ], $overrides));
    }

    private function check(
        string $operation,
        int $recordId = 1,
        int $organizationId = 101
    ): void {
        DB::transaction(function () use (
            $operation,
            $recordId,
            $organizationId
        ) {
            app(Boundary::class)->assertExistingLocked(
                $organizationId,
                $operation,
                $recordId
            );
        });
    }

    private function denied(
        string $operation,
        int $recordId = 1,
        int $organizationId = 101,
        int $status = 403
    ): void {
        try {
            $this->check(
                $operation,
                $recordId,
                $organizationId
            );

            $this->fail('Unsafe settlement record accepted.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                $status,
                $exception->getStatusCode()
            );
        }
    }

    public function test_existing_incoming_invoice_is_candidate(): void
    {
        $this->assertSame(
            Policy::SETTLEMENT_ONLY,
            app(Policy::class)->mode(101, 'finance')
        );

        $this->check(Policy::SUBMIT_INCOMING);
        $this->assertDatabaseCount('academy_invoices', 2);
    }

    public function test_existing_outgoing_obligation_is_candidate(): void
    {
        $this->check(Policy::SUBMIT_OUTGOING);
        $this->assertDatabaseCount('academy_outgoing_obligations', 2);
    }

    public function test_pending_incoming_review_is_candidate(): void
    {
        $this->check(Policy::REVIEW_INCOMING);
        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => 1,
            'status' => 'pending',
        ]);
    }

    public function test_pending_outgoing_review_is_candidate(): void
    {
        $this->check(Policy::REVIEW_OUTGOING);
        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => 1,
            'status' => 'pending',
        ]);
    }

    public function test_disputed_incoming_reconciliation_is_candidate(): void
    {
        DB::table('academy_payment_submissions')
            ->where('id', 1)
            ->update(['status' => 'disputed']);

        $this->check(Policy::RECONCILE_INCOMING);

        $this->assertDatabaseHas('academy_payment_submissions', [
            'id' => 1,
            'status' => 'disputed',
        ]);
    }

    public function test_disputed_outgoing_reconciliation_is_candidate(): void
    {
        DB::table('academy_outgoing_submissions')
            ->where('id', 1)
            ->update(['status' => 'disputed']);

        $this->check(Policy::RECONCILE_OUTGOING);

        $this->assertDatabaseHas('academy_outgoing_submissions', [
            'id' => 1,
            'status' => 'disputed',
        ]);
    }

    public function test_new_business_operations_are_denied(): void
    {
        foreach ([
            Policy::CREATE_INVOICE,
            Policy::CREATE_OBLIGATION,
            'create_teaching',
            'unknown_operation',
        ] as $operation) {
            $this->denied($operation);
        }
    }

    public function test_unimplemented_settlement_contracts_are_denied(): void
    {
        foreach ([
            Policy::AUTHORIZE_INCOMING_RETRY,
            Policy::AUTHORIZE_OUTGOING_RETRY,
            Policy::GENERATE_EARNED_PAYROLL,
            Policy::READ_HISTORY,
        ] as $operation) {
            $this->denied($operation);
        }
    }

    public function test_cross_tenant_invoices_and_obligations_are_denied(): void
    {
        $this->denied(Policy::SUBMIT_INCOMING, 2);
        $this->denied(Policy::SUBMIT_OUTGOING, 2);

        $this->check(Policy::SUBMIT_INCOMING, 2, 202);
        $this->check(Policy::SUBMIT_OUTGOING, 2, 202);

        $this->assertDatabaseCount('academy_invoices', 2);
    }

    public function test_cross_tenant_submissions_are_denied(): void
    {
        $this->denied(Policy::REVIEW_INCOMING, 1, 202);
        $this->denied(Policy::REVIEW_OUTGOING, 1, 202);
    }

    public function test_cross_tenant_parent_record_is_denied(): void
    {
        $this->incoming(3, 101, 2);
        $this->outgoing(3, 101, 2);

        $this->denied(Policy::REVIEW_INCOMING, 3);
        $this->denied(Policy::REVIEW_OUTGOING, 3);
    }

    public function test_missing_parent_record_is_denied(): void
    {
        $this->incoming(3, 101, 999);
        $this->outgoing(3, 101, 999);

        $this->denied(Policy::REVIEW_INCOMING, 3);
        $this->denied(Policy::REVIEW_OUTGOING, 3);
    }

    public function test_missing_and_invalid_record_ids_are_denied(): void
    {
        foreach ([0, -1, 999] as $id) {
            $this->denied(Policy::SUBMIT_INCOMING, $id);
            $this->denied(Policy::SUBMIT_OUTGOING, $id);
        }
    }

    public function test_closed_financial_records_are_denied(): void
    {
        foreach (['draft', 'paid', 'cancelled', 'void'] as $status) {
            DB::table('academy_invoices')
                ->where('id', 1)
                ->update(['status' => $status]);

            DB::table('academy_outgoing_obligations')
                ->where('id', 1)
                ->update(['status' => $status]);

            $this->denied(Policy::SUBMIT_INCOMING);
            $this->denied(Policy::SUBMIT_OUTGOING);
            $this->denied(Policy::REVIEW_INCOMING);
            $this->denied(Policy::REVIEW_OUTGOING);
        }
    }

    public function test_partial_financial_records_remain_candidates(): void
    {
        DB::table('academy_invoices')
            ->where('id', 1)
            ->update(['status' => 'partial']);

        DB::table('academy_outgoing_obligations')
            ->where('id', 1)
            ->update(['status' => 'partial']);

        $this->check(Policy::SUBMIT_INCOMING);
        $this->check(Policy::SUBMIT_OUTGOING);

        $this->assertDatabaseHas('academy_invoices', [
            'id' => 1,
            'status' => 'partial',
        ]);
    }

    public function test_confirmed_submissions_cannot_be_reviewed_again(): void
    {
        foreach ([
            'academy_payment_submissions',
            'academy_outgoing_submissions',
        ] as $table) {
            DB::table($table)
                ->where('id', 1)
                ->update(['status' => 'confirmed']);
        }

        foreach ([
            Policy::REVIEW_INCOMING,
            Policy::REVIEW_OUTGOING,
            Policy::RECONCILE_INCOMING,
            Policy::RECONCILE_OUTGOING,
        ] as $operation) {
            $this->denied($operation);
        }
    }

    public function test_pending_is_not_disputed_reconciliation(): void
    {
        $this->denied(Policy::RECONCILE_INCOMING);
        $this->denied(Policy::RECONCILE_OUTGOING);
    }

    public function test_disputed_is_not_pending_review(): void
    {
        foreach ([
            'academy_payment_submissions',
            'academy_outgoing_submissions',
        ] as $table) {
            DB::table($table)
                ->where('id', 1)
                ->update(['status' => 'disputed']);
        }

        $this->denied(Policy::REVIEW_INCOMING);
        $this->denied(Policy::REVIEW_OUTGOING);
    }

    public function test_currency_mismatch_is_denied(): void
    {
        foreach ([
            'academy_payment_submissions',
            'academy_outgoing_submissions',
        ] as $table) {
            DB::table($table)
                ->where('id', 1)
                ->update(['currency' => 'USD']);
        }

        $this->denied(Policy::REVIEW_INCOMING);
        $this->denied(Policy::REVIEW_OUTGOING);
    }

    public function test_outgoing_recipient_mismatch_is_denied(): void
    {
        DB::table('academy_outgoing_submissions')
            ->where('id', 1)
            ->update(['recipient_user_id' => 99]);

        $this->denied(Policy::REVIEW_OUTGOING);
    }

    public function test_self_confirmation_records_are_denied(): void
    {
        DB::table('academy_payment_submissions')
            ->where('id', 1)
            ->update(['submitted_by' => 10]);

        DB::table('academy_outgoing_submissions')
            ->where('id', 1)
            ->update(['payer_user_id' => 20]);

        $this->denied(Policy::REVIEW_INCOMING);
        $this->denied(Policy::REVIEW_OUTGOING);
    }

    public function test_zero_and_negative_financial_amounts_are_denied(): void
    {
        foreach ([0, -100] as $amount) {
            foreach ([
                'academy_payment_submissions',
                'academy_outgoing_submissions',
            ] as $table) {
                DB::table($table)
                    ->where('id', 1)
                    ->update(['amount_minor' => $amount]);
            }

            $this->denied(Policy::REVIEW_INCOMING);
            $this->denied(Policy::REVIEW_OUTGOING);
        }
    }

    public function test_inactive_and_unconfigured_academies_are_denied(): void
    {
        $this->invoice(3, 303);
        $this->invoice(4, 404);

        $this->denied(Policy::SUBMIT_INCOMING, 3, 303);
        $this->denied(Policy::SUBMIT_INCOMING, 4, 404);
    }

    public function test_missing_financial_schema_fails_closed(): void
    {
        Schema::drop('academy_invoices');

        $this->denied(
            Policy::SUBMIT_INCOMING,
            1,
            101,
            503
        );
    }

    public function test_transaction_is_required(): void
    {
        $this->assertSame(0, DB::transactionLevel());

        try {
            app(Boundary::class)->assertExistingLocked(
                101,
                Policy::SUBMIT_INCOMING,
                1
            );

            $this->fail('Settlement accepted without transaction.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_disabled_enforcement_does_not_grant_settlement(): void
    {
        config([
            'academy-modules.enforcement_enabled' => false,
        ]);

        $this->denied(Policy::SUBMIT_INCOMING);
        $this->denied(Policy::SUBMIT_OUTGOING);
    }

    public function test_disabled_organization_authorization_is_denied(): void
    {
        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->denied(Policy::REVIEW_INCOMING);
        $this->denied(Policy::REVIEW_OUTGOING);
    }

    public function test_operational_mode_still_requires_existing_records(): void
    {
        DB::table('academy_module_revisions')->insert([
            'organization_id' => 101,
            'version' => 2,
            'enabled_modules' => '["finance"]',
        ]);

        $this->assertSame(
            Policy::OPERATIONAL,
            app(Policy::class)->mode(101, 'finance')
        );

        $this->check(Policy::SUBMIT_INCOMING);
        $this->check(Policy::SUBMIT_OUTGOING);

        $this->denied(Policy::SUBMIT_INCOMING, 999);
        $this->denied(Policy::CREATE_INVOICE);
    }

    public function test_denied_boundary_rolls_back_transaction(): void
    {
        try {
            DB::transaction(function () {
                $this->invoice(99, 101);

                app(Boundary::class)->assertExistingLocked(
                    101,
                    Policy::SUBMIT_OUTGOING,
                    999
                );
            });

            $this->fail('Unsafe transaction committed.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('academy_invoices', [
            'id' => 99,
        ]);
    }

    public function test_boundary_does_not_mutate_financial_records(): void
    {
        $tables = [
            'academy_invoices',
            'academy_outgoing_obligations',
            'academy_payment_submissions',
            'academy_outgoing_submissions',
            'academy_module_revisions',
        ];

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = DB::table($table)
                ->orderBy('id')
                ->get()
                ->toJson();
        }

        $this->check(Policy::SUBMIT_INCOMING);
        $this->check(Policy::SUBMIT_OUTGOING);
        $this->check(Policy::REVIEW_INCOMING);
        $this->check(Policy::REVIEW_OUTGOING);

        $this->denied(Policy::SUBMIT_INCOMING, 999);
        $this->denied(Policy::REVIEW_OUTGOING, 1, 202);

        foreach ($tables as $table) {
            $this->assertSame(
                $before[$table],
                DB::table($table)
                    ->orderBy('id')
                    ->get()
                    ->toJson()
            );
        }
    }
}
