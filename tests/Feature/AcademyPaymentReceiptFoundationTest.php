<?php

namespace Tests\Feature;

use App\Models\AcademyPaymentReceiptEvent;
use App\Models\AcademyPaymentSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AcademyPaymentReceiptFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_workflow_schema_is_available(): void
    {
        $this->assertTrue(
            Schema::hasColumns('academy_payment_submissions', [
                'receiving_bank_account_id',
                'previous_submission_id',
                'recipient_user_id',
                'bank_account_snapshot',
                'issue_code',
                'actual_received_minor',
            ])
        );

        $this->assertTrue(
            Schema::hasColumns('academy_payment_receipt_events', [
                'organization_id',
                'submission_id',
                'actor_id',
                'event_type',
                'previous_status',
                'new_status',
                'actual_received_minor',
                'issue_code',
                'remarks',
                'occurred_at_utc',
            ])
        );
    }

    public function test_bank_snapshot_is_encrypted_and_hidden(): void
    {
        $submission = new AcademyPaymentSubmission;

        $snapshot = [
            'bank_name' => 'Testing Bank',
            'account_holder' => 'Testing Academy',
            'account_number' => '123456789012',
        ];

        $submission->forceFill([
            'bank_account_snapshot' => $snapshot,
        ]);

        $raw = $submission->getAttributes()['bank_account_snapshot'];

        $this->assertIsString($raw);

        $this->assertStringNotContainsString(
            '123456789012',
            $raw
        );

        $this->assertSame(
            $snapshot,
            $submission->bank_account_snapshot
        );

        $this->assertArrayNotHasKey(
            'bank_account_snapshot',
            $submission->toArray()
        );
    }

    public function test_receipt_event_uses_explicit_event_time(): void
    {
        $event = new AcademyPaymentReceiptEvent;

        $this->assertFalse($event->usesTimestamps());

        $this->assertSame(
            'immutable_datetime',
            $event->getCasts()['occurred_at_utc']
        );

        $this->assertSame(
            ['*'],
            $event->getGuarded()
        );
    }
}
