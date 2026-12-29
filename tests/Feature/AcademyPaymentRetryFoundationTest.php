<?php

namespace Tests\Feature;

use App\Models\AcademyIncomingRetryAuthorization;
use App\Models\AcademyOutgoingRetryAuthorization;
use App\Services\AcademyPaymentRetryPolicy;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AcademyPaymentRetryFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_retry_authorization_schema_exists(): void
    {
        foreach (['incoming', 'outgoing'] as $direction) {
            $table = 'academy_'.$direction.'_retry_authorizations';

            $this->assertTrue(Schema::hasColumns($table, [
                'organization_id',
                'submission_id',
                'payer_user_id',
                'recipient_user_id',
                'authorized_by',
                'resolution',
                'reason',
                'maximum_minor',
                'currency',
                'authorized_at_utc',
                'expires_at_utc',
                'revoked_at_utc',
                'consumed_at_utc',
                'replacement_submission_id',
            ]));
        }
    }

    public function test_retry_models_protect_mass_assignment(): void
    {
        foreach ([
            new AcademyIncomingRetryAuthorization,
            new AcademyOutgoingRetryAuthorization,
        ] as $model) {
            $this->assertFalse(
                $model->isFillable('authorized_by')
            );

            $this->assertFalse(
                $model->isFillable('maximum_minor')
            );

            $this->assertFalse(
                $model->isFillable('consumed_at_utc')
            );
        }
    }

    private function eligibility(array $overrides = []): void
    {
        app(AcademyPaymentRetryPolicy::class)->assertEligible(
            ...array_replace([
                'status' => 'disputed',
                'actualReceivedMinor' => 0,
                'issueCode' => 'not_received',
                'resolution' => 'transfer_failed',
                'reason' => 'Original bank transfer verified as failed.',
                'finalTransferVerified' => true,
                'maximumMinor' => 10000,
                'outstandingMinor' => 20000,
            ], $overrides)
        );
    }

    public function test_retry_accepts_verified_failed_transfer(): void
    {
        $this->eligibility();

        $this->addToAssertionCount(1);
    }

    public function test_retry_accepts_verified_returned_transfer(): void
    {
        $this->eligibility([
            'resolution' => 'transfer_returned',
        ]);

        $this->addToAssertionCount(1);
    }

    public function test_retry_rejects_unknown_receipt(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'actualReceivedMinor' => null,
        ]);
    }

    public function test_retry_rejects_positive_receipt(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'actualReceivedMinor' => 4000,
        ]);
    }

    public function test_retry_rejects_unverified_transfer(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'finalTransferVerified' => false,
        ]);
    }

    public function test_retry_rejects_wrong_proof_as_new_transfer(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'issueCode' => 'wrong_proof',
        ]);
    }

    public function test_retry_rejects_pending_submission(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'status' => 'pending',
        ]);
    }

    public function test_retry_rejects_confirmed_submission(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'status' => 'confirmed',
        ]);
    }

    public function test_retry_requires_verification_reason(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'reason' => '   ',
        ]);
    }

    public function test_retry_rejects_excess_amount(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'maximumMinor' => 20001,
        ]);
    }

    public function test_retry_rejects_zero_amount(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'maximumMinor' => 0,
        ]);
    }

    public function test_retry_rejects_unrecognized_resolution(): void
    {
        $this->expectException(DomainException::class);

        $this->eligibility([
            'resolution' => 'unknown',
        ]);
    }
}
