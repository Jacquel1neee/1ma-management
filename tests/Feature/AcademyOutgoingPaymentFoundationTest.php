<?php

namespace Tests\Feature;

use App\Models\AcademyOutgoingObligation;
use App\Models\AcademyOutgoingPayment;
use App\Models\AcademyOutgoingReceiptEvent;
use App\Models\AcademyOutgoingSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AcademyOutgoingPaymentFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_outgoing_schema_is_available(): void
    {
        foreach ([
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    public function test_outgoing_ledger_is_separate_from_income(): void
    {
        $this->assertNotSame(
            (new AcademyOutgoingPayment)->getTable(),
            'academy_payments'
        );

        $this->assertNotSame(
            (new AcademyOutgoingObligation)->getTable(),
            'academy_invoices'
        );
    }

    public function test_outgoing_bank_snapshot_is_encrypted_and_hidden(): void
    {
        $submission = new AcademyOutgoingSubmission;

        $snapshot = [
            'bank_name' => 'Test Bank',
            'account_holder' => 'Test Recipient',
            'account_number' => '123456789012',
        ];

        $submission->forceFill([
            'bank_account_snapshot' => $snapshot,
            'proof_path' => 'private/test.png',
            'proof_sha256' => str_repeat('a', 64),
        ]);

        $this->assertSame(
            $snapshot,
            $submission->bank_account_snapshot
        );

        $this->assertStringNotContainsString(
            '123456789012',
            $submission->getAttributes()['bank_account_snapshot']
        );

        $this->assertArrayNotHasKey(
            'bank_account_snapshot',
            $submission->toArray()
        );

        $this->assertArrayNotHasKey(
            'proof_path',
            $submission->toArray()
        );

        $this->assertArrayNotHasKey(
            'proof_sha256',
            $submission->toArray()
        );
    }

    public function test_outgoing_models_protect_mass_assignment(): void
    {
        foreach ([
            new AcademyOutgoingObligation,
            new AcademyOutgoingSubmission,
            new AcademyOutgoingPayment,
            new AcademyOutgoingReceiptEvent,
        ] as $model) {
            $this->assertTrue($model->isGuarded('organization_id'));
            $this->assertTrue($model->isGuarded('amount_minor'));
        }
    }

    public function test_outgoing_submission_has_recipient_review_fields(): void
    {
        $this->assertTrue(Schema::hasColumns(
            'academy_outgoing_submissions',
            [
                'payer_user_id',
                'recipient_user_id',
                'reviewed_by',
                'reviewed_at_utc',
                'actual_received_minor',
                'issue_code',
                'review_reason',
                'previous_submission_id',
            ]
        ));
    }

    public function test_outgoing_events_use_explicit_event_time(): void
    {
        $event = new AcademyOutgoingReceiptEvent;

        $this->assertFalse($event->usesTimestamps());

        $this->assertTrue(Schema::hasColumn(
            $event->getTable(),
            'occurred_at_utc'
        ));
    }

    public function test_outgoing_payment_uses_exact_minor_units(): void
    {
        $payment = new AcademyOutgoingPayment;

        $payment->forceFill([
            'amount_minor' => '5000',
        ]);

        $this->assertSame(5000, $payment->amount_minor);
    }

    public function test_outgoing_obligation_supports_partial_payment_state(): void
    {
        $obligation = new AcademyOutgoingObligation;

        $obligation->forceFill([
            'total_minor' => 20000,
            'status' => 'partial',
            'currency' => 'MYR',
        ]);

        $this->assertSame(20000, $obligation->total_minor);
        $this->assertSame('partial', $obligation->status);
    }
}
