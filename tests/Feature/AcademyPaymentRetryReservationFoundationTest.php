<?php

namespace Tests\Feature;

use App\Models\AcademyIncomingRetryAuthorization;
use App\Models\AcademyIncomingRetryTransferReservation;
use App\Models\AcademyOutgoingRetryTransferReservation;
use App\Services\AcademyRetryTransferReservationPolicy;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcademyPaymentRetryReservationFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function grant(array $overrides = []): AcademyIncomingRetryAuthorization
    {
        return (new AcademyIncomingRetryAuthorization)->forceFill(
            array_replace([
                'organization_id' => 1,
                'payer_user_id' => 10,
                'recipient_user_id' => 20,
                'authorized_by' => 20,
                'currency' => 'MYR',
                'maximum_minor' => 2000,
                'resolution' => 'transfer_failed',
                'authorized_at_utc' => now('UTC')->subHour(),
                'expires_at_utc' => now('UTC')->addHour(),
                'revoked_at_utc' => null,
                'consumed_at_utc' => null,
                'replacement_submission_id' => null,
            ], $overrides)
        );
    }

    private function reservation(
        array $overrides = []
    ): AcademyIncomingRetryTransferReservation {
        return (new AcademyIncomingRetryTransferReservation)->forceFill(
            array_replace([
                'organization_id' => 1,
                'authorization_id' => 5,
                'payer_user_id' => 10,
                'recipient_user_id' => 20,
                'receiving_bank_account_id' => 30,
                'currency' => 'MYR',
                'amount_minor' => 2000,
                'status' => 'reserved',
                'reserved_at_utc' => now('UTC')->subHours(2),
                'transfer_deadline_at_utc' => now('UTC')->subHour(),
                'closed_at_utc' => null,
            ], $overrides)
        );
    }

    private function policy(): AcademyRetryTransferReservationPolicy
    {
        return app(AcademyRetryTransferReservationPolicy::class);
    }

    public function test_retry_reservation_schema_exists(): void
    {
        foreach (['incoming', 'outgoing'] as $direction) {
            $this->assertTrue(Schema::hasColumns(
                'academy_'.$direction.'_retry_reservations',
                [
                    'organization_id',
                    'authorization_id',
                    'payer_user_id',
                    'recipient_user_id',
                    'receiving_bank_account_id',
                    'amount_minor',
                    'currency',
                    'status',
                    'reserved_at_utc',
                    'transfer_deadline_at_utc',
                    'closed_at_utc',
                    'closed_by',
                    'closure_reason',
                ]
            ));
        }
    }

    public function test_retry_reservation_models_are_guarded(): void
    {
        $this->assertTrue(
            (new AcademyIncomingRetryTransferReservation)
                ->isGuarded('amount_minor')
        );

        $this->assertTrue(
            (new AcademyOutgoingRetryTransferReservation)
                ->isGuarded('status')
        );
    }

    public function test_retry_reservation_accepts_valid_grant(): void
    {
        $this->policy()->assertReservable(
            $this->grant(),
            1,
            10,
            20,
            'MYR',
            2000,
            3000,
            CarbonImmutable::now('UTC')
        );

        $this->addToAssertionCount(1);
    }

    public static function invalidGrantProvider(): array
    {
        return [
            'wrong tenant' => [['organization_id' => 2]],
            'wrong payer' => [['payer_user_id' => 11]],
            'wrong recipient' => [['recipient_user_id' => 21]],
            'wrong authorizer' => [['authorized_by' => 21]],
            'wrong currency' => [['currency' => 'USD']],
            'excess amount' => [['maximum_minor' => 1999]],
            'invalid resolution' => [['resolution' => 'wrong_proof']],
            'expired' => [['expires_at_utc' => '2000-01-01 00:00:00']],
            'future' => [['authorized_at_utc' => '2099-01-01 00:00:00']],
            'revoked' => [['revoked_at_utc' => '2026-01-01 00:00:00']],
            'consumed' => [['consumed_at_utc' => '2026-01-01 00:00:00']],
            'replacement' => [['replacement_submission_id' => 99]],
        ];
    }

    #[DataProvider('invalidGrantProvider')]
    public function test_retry_reservation_rejects_invalid_grant(
        array $overrides
    ): void {
        $this->expectException(DomainException::class);

        $this->policy()->assertReservable(
            $this->grant($overrides),
            1,
            10,
            20,
            'MYR',
            2000,
            3000,
            CarbonImmutable::now('UTC')
        );
    }

    public function test_retry_reservation_rejects_excess_balance(): void
    {
        $this->expectException(DomainException::class);

        $this->policy()->assertReservable(
            $this->grant(),
            1,
            10,
            20,
            'MYR',
            2000,
            1999,
            CarbonImmutable::now('UTC')
        );
    }

    public function test_retry_reservation_expiration_still_blocks_transfer(): void
    {
        $reservation = $this->reservation();

        $this->assertTrue(
            $reservation->transfer_deadline_at_utc->isPast()
        );

        $this->assertTrue(
            $this->policy()->blocksAnotherTransfer($reservation)
        );
    }

    public function test_retry_reservation_accepts_matching_late_proof(): void
    {
        $this->policy()->assertProofMatches(
            $this->reservation(),
            1,
            10,
            20,
            30,
            'MYR',
            2000
        );

        $this->addToAssertionCount(1);
    }

    public static function invalidProofProvider(): array
    {
        return [
            'wrong tenant' => [['organization_id' => 2]],
            'wrong payer' => [['payer_user_id' => 11]],
            'wrong recipient' => [['recipient_user_id' => 21]],
            'wrong bank' => [['receiving_bank_account_id' => 31]],
            'wrong currency' => [['currency' => 'USD']],
            'larger amount' => [['amount_minor' => 2001]],
            'smaller amount' => [['amount_minor' => 1999]],
            'closed' => [['status' => 'verified_no_transfer']],
            'already submitted' => [['status' => 'proof_submitted']],
        ];
    }

    #[DataProvider('invalidProofProvider')]
    public function test_retry_reservation_rejects_mismatched_proof(
        array $overrides
    ): void {
        $this->expectException(DomainException::class);

        $this->policy()->assertProofMatches(
            $this->reservation($overrides),
            1,
            10,
            20,
            30,
            'MYR',
            2000
        );
    }

    public function test_retry_reservation_requires_payer_confirmation(): void
    {
        $this->expectException(DomainException::class);

        $this->policy()->assertCanCloseWithoutTransfer(
            $this->reservation(),
            20,
            false,
            true,
            'No transfer received.'
        );
    }

    public function test_retry_reservation_requires_recipient_verification(): void
    {
        $this->expectException(DomainException::class);

        $this->policy()->assertCanCloseWithoutTransfer(
            $this->reservation(),
            20,
            true,
            false,
            'Payer did not transfer.'
        );
    }

    public function test_retry_reservation_payer_cannot_release(): void
    {
        $this->expectException(DomainException::class);

        $this->policy()->assertCanCloseWithoutTransfer(
            $this->reservation(),
            10,
            true,
            true,
            'No transfer.'
        );
    }

    public function test_retry_reservation_other_recipient_cannot_release(): void
    {
        $this->expectException(DomainException::class);

        $this->policy()->assertCanCloseWithoutTransfer(
            $this->reservation(),
            21,
            true,
            true,
            'No transfer.'
        );
    }

    public function test_retry_reservation_verified_release_is_eligible(): void
    {
        $this->policy()->assertCanCloseWithoutTransfer(
            $this->reservation(),
            20,
            true,
            true,
            'Payer confirmed no transfer and recipient checked bank.'
        );

        $this->addToAssertionCount(1);
    }

    public function test_retry_reservation_closed_history_does_not_block(): void
    {
        $this->assertFalse(
            $this->policy()->blocksAnotherTransfer(
                $this->reservation([
                    'status' => 'verified_no_transfer',
                ])
            )
        );
    }
}
