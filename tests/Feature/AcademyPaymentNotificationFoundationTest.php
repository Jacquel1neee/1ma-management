<?php

namespace Tests\Feature;

use App\Services\AcademyPaymentNotificationService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AcademyPaymentNotificationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_notification_schema_is_available(): void
    {
        $this->assertTrue(Schema::hasTable('academy_notifications'));

        $this->assertTrue(Schema::hasColumns(
            'academy_notifications',
            [
                'organization_id',
                'user_id',
                'module',
                'event_type',
                'event_key',
                'title',
                'message',
                'read_at',
            ]
        ));
    }

    public function test_payment_notification_service_resolves(): void
    {
        $this->assertInstanceOf(
            AcademyPaymentNotificationService::class,
            app(AcademyPaymentNotificationService::class)
        );
    }

    public function test_payment_notification_rejects_invalid_direction(): void
    {
        $this->expectException(DomainException::class);

        DB::transaction(fn () => app(
            AcademyPaymentNotificationService::class
        )->record('invalid', 1, 1, 1, 'proof_submitted'));
    }

    public function test_payment_notification_rejects_missing_submission(): void
    {
        $this->expectException(DomainException::class);

        DB::transaction(fn () => app(
            AcademyPaymentNotificationService::class
        )->record('incoming', 999999, 999999, 1, 'proof_submitted'));
    }

    public function test_payment_notification_rejects_invalid_event_id(): void
    {
        $this->expectException(DomainException::class);

        DB::transaction(fn () => app(
            AcademyPaymentNotificationService::class
        )->record('outgoing', 1, 1, 0, 'proof_submitted'));
    }
}
