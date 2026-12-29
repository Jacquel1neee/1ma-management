<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;

class AcademyRetryTransferReservationPolicy
{
    public function assertReservable(
        Model $authorization,
        int $organizationId,
        int $payerId,
        int $recipientId,
        string $currency,
        int $amountMinor,
        int $outstandingMinor,
        CarbonImmutable $now
    ): void {
        if (
            (int) $authorization->organization_id !== $organizationId
            || (int) $authorization->payer_user_id !== $payerId
            || (int) $authorization->recipient_user_id !== $recipientId
            || (int) $authorization->authorized_by !== $recipientId
            || $payerId === $recipientId
            || $authorization->currency !== $currency
            || $authorization->revoked_at_utc !== null
            || $authorization->consumed_at_utc !== null
            || $authorization->replacement_submission_id !== null
            || ! $authorization->authorized_at_utc
            || ! $authorization->expires_at_utc
            || $authorization->authorized_at_utc > $now
            || $authorization->expires_at_utc <= $now
            || ! in_array(
                $authorization->resolution,
                ['transfer_failed', 'transfer_returned'],
                true
            )
            || $amountMinor < 1
            || $amountMinor > 99999999
            || $amountMinor > (int) $authorization->maximum_minor
            || $amountMinor > $outstandingMinor
        ) {
            throw new DomainException(
                'Transfer reservation is not authorized.'
            );
        }
    }

    public function assertProofMatches(
        Model $reservation,
        int $organizationId,
        int $payerId,
        int $recipientId,
        int $bankAccountId,
        string $currency,
        int $amountMinor
    ): void {
        if (
            $reservation->status !== 'reserved'
            || $reservation->closed_at_utc !== null
            || (int) $reservation->organization_id !== $organizationId
            || (int) $reservation->payer_user_id !== $payerId
            || (int) $reservation->recipient_user_id !== $recipientId
            || (int) $reservation->receiving_bank_account_id
                !== $bankAccountId
            || $reservation->currency !== $currency
            || (int) $reservation->amount_minor !== $amountMinor
            || $payerId === $recipientId
        ) {
            throw new DomainException(
                'Proof does not match the reserved transfer.'
            );
        }
    }

    public function blocksAnotherTransfer(Model $reservation): bool
    {
        // Time passing is not evidence that a transfer failed.
        // An unresolved reservation must remain blocked.
        return $reservation->status === 'reserved';
    }

    public function assertCanCloseWithoutTransfer(
        Model $reservation,
        int $actorId,
        bool $payerConfirmedNoTransfer,
        bool $recipientVerifiedNoReceipt,
        string $reason
    ): void {
        if (
            $reservation->status !== 'reserved'
            || $reservation->closed_at_utc !== null
            || (int) $reservation->recipient_user_id !== $actorId
            || (int) $reservation->payer_user_id === $actorId
            || ! $payerConfirmedNoTransfer
            || ! $recipientVerifiedNoReceipt
            || trim($reason) === ''
            || mb_strlen($reason) > 500
        ) {
            throw new DomainException(
                'Unresolved transfer cannot be released.'
            );
        }
    }
}
