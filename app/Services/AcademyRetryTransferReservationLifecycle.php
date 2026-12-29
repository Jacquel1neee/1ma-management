<?php

namespace App\Services;

use App\Models\AcademyIncomingRetryAuthorization;
use App\Models\AcademyIncomingRetryTransferReservation;
use App\Models\AcademyOutgoingRetryAuthorization;
use App\Models\AcademyOutgoingRetryTransferReservation;
use App\Models\ReceivingBankAccount;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class AcademyRetryTransferReservationLifecycle
{
    public function __construct(
        private AcademyRetryTransferReservationPolicy $policy,
        private AcademyPaymentRetryLifecycle $retries
    ) {}

    private function configuration(string $direction): array
    {
        return match ($direction) {
            'incoming' => [
                AcademyIncomingRetryAuthorization::class,
                AcademyIncomingRetryTransferReservation::class,
                'academy_payment_submissions',
            ],
            'outgoing' => [
                AcademyOutgoingRetryAuthorization::class,
                AcademyOutgoingRetryTransferReservation::class,
                'academy_outgoing_submissions',
            ],
            default => throw new DomainException('Invalid transfer direction.'),
        };
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new DomainException('Transfer reservation requires a transaction.');
        }
    }

    private function lockOrganization(int $organizationId): void
    {
        $this->requireTransaction();

        if (! DB::table('organizations')
            ->where('id', $organizationId)
            ->lockForUpdate()
            ->first()) {
            throw new DomainException('Organization is unavailable.');
        }
    }

    private function lockSource(
        string $direction,
        int $organizationId,
        int $submissionId
    ): object {
        [, , $table] = $this->configuration($direction);

        $source = DB::table($table)
            ->where('organization_id', $organizationId)
            ->where('id', $submissionId)
            ->lockForUpdate()
            ->first();

        if (! $source) {
            throw new DomainException('Transfer source is unavailable.');
        }

        return $source;
    }

    public function reserveLocked(
        string $direction,
        int $organizationId,
        int $submissionId,
        int $payerId,
        int $recipientId,
        int $bankAccountId,
        string $currency,
        int $amountMinor,
        int $outstandingMinor
    ): Model {
        $this->lockOrganization($organizationId);

        $this->lockSource(
            $direction,
            $organizationId,
            $submissionId
        );

        [$authorizationModel, $reservationModel] =
            $this->configuration($direction);

        $authorization = $this->retries->requireActiveLocked(
            $direction,
            $organizationId,
            $submissionId,
            $payerId,
            $recipientId,
            $currency,
            $amountMinor
        );

        $now = CarbonImmutable::now('UTC');

        $this->policy->assertReservable(
            $authorization,
            $organizationId,
            $payerId,
            $recipientId,
            $currency,
            $amountMinor,
            $outstandingMinor,
            $now
        );

        $authorizationIds = $authorizationModel::query()
            ->where('organization_id', $organizationId)
            ->where('submission_id', $submissionId)
            ->lockForUpdate()
            ->pluck('id');

        if ($reservationModel::query()
            ->where('organization_id', $organizationId)
            ->whereIn('authorization_id', $authorizationIds)
            ->where('status', 'reserved')
            ->lockForUpdate()
            ->first()) {
            throw new DomainException('An unresolved transfer reservation already exists.');
        }

        if ($reservationModel::query()
            ->where('organization_id', $organizationId)
            ->where('authorization_id', $authorization->id)
            ->lockForUpdate()
            ->first()) {
            throw new DomainException('This authorization already has reservation history.');
        }

        $bankQuery = DB::table('receiving_bank_accounts')
            ->where('organization_id', $organizationId)
            ->where('id', $bankAccountId)
            ->where('is_active', true);

        if ($direction === 'incoming') {
            $bankQuery->whereNull('recipient_user_id');

            $source = $this->lockSource(
                $direction,
                $organizationId,
                $submissionId
            );

            if ((int) $source->receiving_bank_account_id !== $bankAccountId) {
                throw new DomainException(
                    'Incoming reservation must use the authorized receiving bank.'
                );
            }
        } else {
            $bankQuery->where('recipient_user_id', $recipientId);
        }

        $bank = $bankQuery->lockForUpdate()->first();

        if (! $bank) {
            throw new DomainException('Receiving bank is unavailable.');
        }

        $bankModel = ReceivingBankAccount::query()
            ->where('organization_id', $organizationId)
            ->whereKey($bankAccountId)
            ->lockForUpdate()
            ->firstOrFail();

        $snapshot = [
            'bank_name' => $bankModel->bank_name,
            'account_holder' => $bankModel->account_holder,
            'account_number' => $bankModel->account_number,
        ];

        foreach ($snapshot as $value) {
            if (! is_string($value) || trim($value) === '') {
                throw new DomainException(
                    'Receiving bank details are incomplete.'
                );
            }
        }

        $snapshot['receiving_bank_account_id'] = $bankAccountId;
        $snapshot['organization_id'] = $organizationId;
        $snapshot['recipient_user_id'] = $recipientId;

        $encryptedSnapshot = Crypt::encryptString(
            json_encode($snapshot, JSON_THROW_ON_ERROR)
        );

        $reservation = new $reservationModel;

        $reservation->forceFill([
            'organization_id' => $organizationId,
            'authorization_id' => $authorization->id,
            'payer_user_id' => $payerId,
            'recipient_user_id' => $recipientId,
            'receiving_bank_account_id' => $bankAccountId,
            'bank_snapshot' => $encryptedSnapshot,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'status' => 'reserved',
            'reserved_at_utc' => $now,
            'transfer_deadline_at_utc' => $authorization->expires_at_utc,
        ])->save();

        return $reservation;
    }

    private function reservationLocked(
        string $direction,
        int $organizationId,
        int $reservationId
    ): array {
        $this->lockOrganization($organizationId);

        [$authorizationModel, $reservationModel] =
            $this->configuration($direction);

        $reservation = $reservationModel::query()
            ->where('organization_id', $organizationId)
            ->whereKey($reservationId)
            ->first();

        if (! $reservation) {
            throw new DomainException('Transfer reservation is unavailable.');
        }

        $authorization = $authorizationModel::query()
            ->where('organization_id', $organizationId)
            ->whereKey($reservation->authorization_id)
            ->first();

        if (! $authorization) {
            throw new DomainException('Transfer authorization is unavailable.');
        }

        $this->lockSource(
            $direction,
            $organizationId,
            (int) $authorization->submission_id
        );

        $authorization = $authorizationModel::query()
            ->where('organization_id', $organizationId)
            ->whereKey($authorization->id)
            ->lockForUpdate()
            ->firstOrFail();

        $reservation = $reservationModel::query()
            ->where('organization_id', $organizationId)
            ->whereKey($reservationId)
            ->lockForUpdate()
            ->firstOrFail();

        if ($reservation->status !== 'reserved') {
            throw new DomainException('Transfer reservation is closed.');
        }

        return [$reservation, $authorization];
    }

    /**
     * Validate evidence of an existing reserved transfer.
     *
     * This does not authorize another transfer or expose bank details.
     * The caller must authenticate the payer and own the transaction.
     */
    public function requireReservedProofLocked(
        string $direction,
        int $organizationId,
        int $reservationId,
        int $submissionId,
        int $payerId,
        int $recipientId,
        int $bankAccountId,
        string $currency,
        int $amountMinor
    ): array {
        [$reservation, $authorization] = $this->reservationLocked(
            $direction,
            $organizationId,
            $reservationId
        );

        $this->policy->assertProofMatches(
            $reservation,
            $organizationId,
            $payerId,
            $recipientId,
            $bankAccountId,
            $currency,
            $amountMinor
        );

        if (
            (int) $authorization->submission_id !== $submissionId
            || (int) $authorization->payer_user_id !== $payerId
            || (int) $authorization->recipient_user_id !== $recipientId
            || (int) $authorization->authorized_by !== $recipientId
            || $authorization->currency !== $currency
            || $authorization->consumed_at_utc !== null
            || $authorization->replacement_submission_id !== null
            || $amountMinor > (int) $authorization->maximum_minor
        ) {
            throw new DomainException(
                'Reserved transfer authorization does not match the proof.'
            );
        }

        $source = $this->lockSource(
            $direction,
            $organizationId,
            $submissionId
        );

        $payerColumn = $direction === 'incoming'
            ? 'submitted_by'
            : 'payer_user_id';

        if (
            (int) $source->{$payerColumn} !== $payerId
            || (int) $source->recipient_user_id !== $recipientId
            || $source->currency !== $currency
            || $source->status !== 'disputed'
            || $source->actual_received_minor === null
            || (int) $source->actual_received_minor !== 0
            || $source->issue_code !== 'not_received'
        ) {
            throw new DomainException(
                'Reserved transfer source requires reconciliation.'
            );
        }

        [, , $submissionTable] = $this->configuration($direction);

        $paymentTable = $direction === 'incoming'
            ? 'academy_payments'
            : 'academy_outgoing_payments';

        if (
            DB::table($submissionTable)
                ->where('organization_id', $organizationId)
                ->where('previous_submission_id', $submissionId)
                ->exists()
            || DB::table($paymentTable)
                ->where('organization_id', $organizationId)
                ->where('submission_id', $submissionId)
                ->exists()
        ) {
            throw new DomainException(
                'Reserved transfer has already been processed.'
            );
        }

        $snapshot = json_decode(
            Crypt::decryptString($reservation->bank_snapshot),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            ! is_array($snapshot)
            || ($snapshot['organization_id'] ?? null) !== $organizationId
            || ($snapshot['receiving_bank_account_id'] ?? null) !== $bankAccountId
            || ($snapshot['recipient_user_id'] ?? null) !== $recipientId
        ) {
            throw new DomainException(
                'Reserved bank snapshot does not match the transfer.'
            );
        }

        foreach (['bank_name', 'account_holder', 'account_number'] as $key) {
            if (
                ! is_string($snapshot[$key] ?? null)
                || trim($snapshot[$key]) === ''
            ) {
                throw new DomainException(
                    'Reserved bank snapshot is incomplete.'
                );
            }
        }

        return [$reservation, $authorization, $snapshot];
    }

    public function confirmNoTransferLocked(
        string $direction,
        int $organizationId,
        int $reservationId,
        int $payerId,
        bool $confirmed
    ): void {
        [$reservation] = $this->reservationLocked(
            $direction,
            $organizationId,
            $reservationId
        );

        if (
            ! $confirmed
            || (int) $reservation->payer_user_id !== $payerId
        ) {
            throw new DomainException('Payer confirmation is required.');
        }

        if ($reservation->payer_no_transfer_at_utc !== null) {
            return;
        }

        $reservation->forceFill([
            'payer_no_transfer_at_utc' => CarbonImmutable::now('UTC'),
        ])->save();
    }

    public function releaseLocked(
        string $direction,
        int $organizationId,
        int $reservationId,
        int $recipientId,
        bool $receiptChecked,
        string $reason
    ): void {
        [$reservation, $authorization] = $this->reservationLocked(
            $direction,
            $organizationId,
            $reservationId
        );

        $reason = trim($reason);

        $this->policy->assertCanCloseWithoutTransfer(
            $reservation,
            $recipientId,
            $reservation->payer_no_transfer_at_utc !== null,
            $receiptChecked,
            $reason
        );

        if (
            $authorization->consumed_at_utc !== null
            || $authorization->replacement_submission_id !== null
        ) {
            throw new DomainException('A replacement payment already exists.');
        }

        $now = CarbonImmutable::now('UTC');

        if ($authorization->revoked_at_utc === null) {
            $authorization->forceFill([
                'revoked_at_utc' => $now,
            ])->save();
        }

        $reservation->forceFill([
            'status' => 'verified_no_transfer',
            'closed_at_utc' => $now,
            'closed_by' => $recipientId,
            'closure_reason' => $reason,
        ])->save();
    }
}
