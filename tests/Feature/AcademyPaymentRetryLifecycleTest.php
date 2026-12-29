<?php

namespace Tests\Feature;

use App\Models\AcademyIncomingRetryAuthorization;
use App\Models\AcademyOutgoingRetryAuthorization;
use App\Services\AcademyPaymentRetryLifecycle;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AcademyPaymentRetryLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function nowUtc(): CarbonImmutable
    {
        return CarbonImmutable::parse(
            '2026-12-28 08:00:00',
            'UTC'
        );
    }

    private function grant(array $overrides = [])
    {
        $grant = new AcademyIncomingRetryAuthorization;

        return $grant->forceFill(array_replace([
            'organization_id' => 1,
            'submission_id' => 10,
            'payer_user_id' => 20,
            'recipient_user_id' => 30,
            'authorized_by' => 30,
            'currency' => 'MYR',
            'maximum_minor' => 10000,
            'resolution' => 'transfer_failed',
            'reason' => 'Original transfer verified as failed.',
            'authorized_at_utc' => $this->nowUtc()->subHour(),
            'expires_at_utc' => $this->nowUtc()->addHours(23),
        ], $overrides));
    }

    private function validateGrant(
        array $overrides = [],
        int $payer = 20,
        int $recipient = 30,
        string $currency = 'MYR',
        int $amount = 10000
    ): void {
        app(AcademyPaymentRetryLifecycle::class)->assertGrant(
            $this->grant($overrides),
            $payer,
            $recipient,
            $currency,
            $amount,
            $this->nowUtc()
        );
    }

    public function test_retry_lifecycle_service_resolves(): void
    {
        $this->assertInstanceOf(
            AcademyPaymentRetryLifecycle::class,
            app(AcademyPaymentRetryLifecycle::class)
        );
    }

    public function test_retry_lifecycle_accepts_active_grant(): void
    {
        $this->validateGrant();

        $this->addToAssertionCount(1);
    }

    public function test_retry_lifecycle_accepts_lower_amount(): void
    {
        $this->validateGrant(amount: 5000);

        $this->addToAssertionCount(1);
    }

    public function test_retry_lifecycle_rejects_expired_grant(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'expires_at_utc' => $this->nowUtc(),
        ]);
    }

    public function test_retry_lifecycle_rejects_future_grant(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'authorized_at_utc' => $this->nowUtc()->addHour(),
        ]);
    }

    public function test_retry_lifecycle_rejects_revoked_grant(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'revoked_at_utc' => $this->nowUtc()->subMinute(),
        ]);
    }

    public function test_retry_lifecycle_rejects_consumed_grant(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'consumed_at_utc' => $this->nowUtc()->subMinute(),
            'replacement_submission_id' => 11,
        ]);
    }

    public function test_retry_lifecycle_rejects_wrong_payer(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant(payer: 99);
    }

    public function test_retry_lifecycle_rejects_wrong_recipient(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant(recipient: 99);
    }

    public function test_retry_lifecycle_rejects_self_authorization(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'recipient_user_id' => 20,
            'authorized_by' => 20,
        ], recipient: 20);
    }

    public function test_retry_lifecycle_rejects_wrong_authorizer(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'authorized_by' => 99,
        ]);
    }

    public function test_retry_lifecycle_rejects_wrong_currency(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant(currency: 'USD');
    }

    public function test_retry_lifecycle_rejects_excess_amount(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant(amount: 10001);
    }

    public function test_retry_lifecycle_rejects_zero_amount(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant(amount: 0);
    }

    public function test_retry_lifecycle_rejects_invalid_resolution(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'resolution' => 'wrong_proof',
        ]);
    }

    public function test_retry_lifecycle_rejects_replacement_without_consumption(): void
    {
        $this->expectException(DomainException::class);

        $this->validateGrant([
            'replacement_submission_id' => 11,
        ]);
    }

    public function test_retry_lifecycle_rejects_missing_source(): void
    {
        $this->expectException(DomainException::class);

        app(AcademyPaymentRetryLifecycle::class)->requireActiveLocked(
            'incoming',
            999999,
            999999,
            20,
            30,
            'MYR',
            10000
        );
    }

    public function test_retry_lifecycle_rejects_invalid_direction(): void
    {
        $this->expectException(DomainException::class);

        app(AcademyPaymentRetryLifecycle::class)->requireActiveLocked(
            'invalid',
            1,
            10,
            20,
            30,
            'MYR',
            10000
        );
    }

    public function test_retry_lifecycle_incoming_history_cannot_be_deleted(): void
    {
        $model = $this->grant();
        $model->exists = true;

        $this->expectException(LogicException::class);

        $model->delete();
    }

    public function test_retry_lifecycle_outgoing_history_cannot_be_deleted(): void
    {
        $model = new AcademyOutgoingRetryAuthorization;
        $model->exists = true;

        $this->expectException(LogicException::class);

        $model->delete();
    }

    public function test_retry_lifecycle_utc_round_trip(): void
    {
        $previousTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Asia/Kuala_Lumpur');

            $expected = CarbonImmutable::parse(
                '2026-12-28 09:00:00',
                'UTC'
            );

            foreach ([
                new AcademyIncomingRetryAuthorization,
                new AcademyOutgoingRetryAuthorization,
            ] as $model) {
                foreach ([
                    'authorized_at_utc',
                    'expires_at_utc',
                    'revoked_at_utc',
                    'consumed_at_utc',
                ] as $field) {
                    $model->forceFill([
                        $field => $expected,
                    ]);

                    $this->assertSame(
                        '2026-12-28 09:00:00',
                        $model->getAttributes()[$field]
                    );

                    $this->assertSame(
                        $expected->getTimestamp(),
                        $model->{$field}->getTimestamp()
                    );

                    $this->assertSame(
                        'UTC',
                        $model->{$field}->getTimezone()->getName()
                    );
                }
            }
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function test_retry_lifecycle_utc_hydration(): void
    {
        $previousTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Asia/Kuala_Lumpur');

            foreach ([
                new AcademyIncomingRetryAuthorization,
                new AcademyOutgoingRetryAuthorization,
            ] as $model) {
                $model->setRawAttributes([
                    'authorized_at_utc' => '2026-12-28 09:00:00',
                    'expires_at_utc' => '2026-12-29 09:00:00',
                    'revoked_at_utc' => null,
                    'consumed_at_utc' => null,
                ], true);

                $this->assertSame(
                    '2026-12-28T09:00:00+00:00',
                    $model->authorized_at_utc->toIso8601String()
                );

                $this->assertSame(
                    '2026-12-29T09:00:00+00:00',
                    $model->expires_at_utc->toIso8601String()
                );

                $this->assertNull($model->revoked_at_utc);
                $this->assertNull($model->consumed_at_utc);

                $this->assertTrue(
                    $model->authorized_at_utc->gt(
                        $this->nowUtc()
                    )
                );
            }
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function test_retry_lifecycle_utc_offset_normalization(): void
    {
        foreach ([
            new AcademyIncomingRetryAuthorization,
            new AcademyOutgoingRetryAuthorization,
        ] as $model) {
            $model->forceFill([
                'authorized_at_utc' => '2026-12-28T17:00:00+08:00',
            ]);

            $this->assertSame(
                '2026-12-28 09:00:00',
                $model->getAttributes()['authorized_at_utc']
            );

            $this->assertSame(
                '2026-12-28T09:00:00+00:00',
                $model->authorized_at_utc->toIso8601String()
            );

            $this->assertTrue(
                $model->authorized_at_utc->gt(
                    $this->nowUtc()
                )
            );
        }
    }
}
