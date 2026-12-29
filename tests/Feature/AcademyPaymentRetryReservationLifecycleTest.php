<?php

namespace Tests\Feature;

use App\Models\AcademyIncomingRetryTransferReservation;
use App\Models\AcademyOutgoingRetryTransferReservation;
use App\Services\AcademyRetryTransferReservationLifecycle;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcademyPaymentRetryReservationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_lifecycle_service_resolves(): void
    {
        $this->assertInstanceOf(
            AcademyRetryTransferReservationLifecycle::class,
            app(AcademyRetryTransferReservationLifecycle::class)
        );
    }

    public static function directions(): array
    {
        return [
            'incoming' => [
                'incoming',
                AcademyIncomingRetryTransferReservation::class,
                'airt',
            ],
            'outgoing' => [
                'outgoing',
                AcademyOutgoingRetryTransferReservation::class,
                'aort',
            ],
        ];
    }

    #[DataProvider('directions')]
    public function test_reservation_lifecycle_composite_foreign_keys(
        string $direction,
        string $model,
        string $prefix
    ): void {
        $table = (new $model)->getTable();

        $foreignKeys = collect(Schema::getForeignKeys($table));

        $authorization = $foreignKeys->first(
            fn (array $key): bool => $key['foreign_table'] ===
                'academy_'.$direction.'_retry_authorizations'
        );

        $bank = $foreignKeys->first(
            fn (array $key): bool => $key['foreign_table'] === 'receiving_bank_accounts'
        );

        $this->assertNotNull($authorization);
        $this->assertNotNull($bank);

        $this->assertSame([
            'organization_id',
            'authorization_id',
            'payer_user_id',
            'recipient_user_id',
        ], $authorization['columns']);

        $this->assertSame([
            'organization_id',
            'id',
            'payer_user_id',
            'recipient_user_id',
        ], $authorization['foreign_columns']);

        $this->assertSame(
            $direction === 'incoming'
                ? ['organization_id', 'receiving_bank_account_id']
                : ['organization_id', 'receiving_bank_account_id', 'recipient_user_id'],
            $bank['columns']
        );

        $this->assertSame(
            $direction === 'incoming'
                ? ['organization_id', 'id']
                : ['organization_id', 'id', 'recipient_user_id'],
            $bank['foreign_columns']
        );

        $this->assertTrue(
            Schema::hasColumn($table, 'payer_no_transfer_at_utc')
        );
    }

    #[DataProvider('directions')]
    public function test_reservation_lifecycle_rejects_missing_source(
        string $direction,
        string $model,
        string $prefix
    ): void {
        $this->expectException(DomainException::class);

        DB::transaction(function () use ($direction): void {
            app(AcademyRetryTransferReservationLifecycle::class)
                ->reserveLocked(
                    $direction,
                    PHP_INT_MAX,
                    PHP_INT_MAX,
                    10,
                    20,
                    30,
                    'MYR',
                    2000,
                    3000
                );
        });
    }

    #[DataProvider('directions')]
    public function test_reservation_lifecycle_rejects_missing_confirmation(
        string $direction,
        string $model,
        string $prefix
    ): void {
        $this->expectException(DomainException::class);

        DB::transaction(function () use ($direction): void {
            app(AcademyRetryTransferReservationLifecycle::class)
                ->confirmNoTransferLocked(
                    $direction,
                    PHP_INT_MAX,
                    PHP_INT_MAX,
                    10,
                    true
                );
        });
    }

    #[DataProvider('directions')]
    public function test_reservation_lifecycle_rejects_missing_release(
        string $direction,
        string $model,
        string $prefix
    ): void {
        $this->expectException(DomainException::class);

        DB::transaction(function () use ($direction): void {
            app(AcademyRetryTransferReservationLifecycle::class)
                ->releaseLocked(
                    $direction,
                    PHP_INT_MAX,
                    PHP_INT_MAX,
                    20,
                    true,
                    'Verified no transfer.'
                );
        });
    }
}
