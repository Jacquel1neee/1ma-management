<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AcademyPaymentPayerAuthorization;
use App\Services\AcademyPaymentSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AcademyPaymentPayerAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_authorization_schema_is_available(): void
    {
        $this->assertTrue(
            Schema::hasColumns('academy_payment_authorizations', [
                'organization_id',
                'invoice_id',
                'payer_user_id',
                'recipient_user_id',
                'receiving_bank_account_id',
                'granted_by',
                'is_active',
                'expires_at_utc',
                'revoked_at_utc',
            ])
        );

        $this->assertTrue(
            Schema::hasColumn(
                'academy_payment_submissions',
                'payment_authorization_id'
            )
        );
    }

    public function test_payment_submission_service_can_be_resolved(): void
    {
        $this->assertInstanceOf(
            AcademyPaymentSubmissionService::class,
            app(AcademyPaymentSubmissionService::class)
        );
    }

    public function test_payment_authorization_remains_feature_locked(): void
    {
        config([
            'organization.authorization_enabled' => false,
        ]);

        $payer = User::factory()->create();

        try {
            app(AcademyPaymentPayerAuthorization::class)
                ->resolve(1, 1, $payer);

            $this->fail('Feature lock was bypassed.');
        } catch (HttpException $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_missing_payment_authorization_is_rejected(): void
    {
        config([
            'organization.authorization_enabled' => true,
        ]);

        $payer = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        try {
            app(AcademyPaymentPayerAuthorization::class)
                ->resolve(1, 999999, $payer);

            $this->fail('Missing authorization was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }
}
