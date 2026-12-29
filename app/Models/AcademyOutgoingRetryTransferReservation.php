<?php

namespace App\Models;

use App\Casts\UtcImmutableDateTime;
use DomainException;
use Illuminate\Database\Eloquent\Model;

class AcademyOutgoingRetryTransferReservation extends Model
{
    protected $table = 'academy_outgoing_retry_reservations';

    protected $guarded = ['*'];

    protected $hidden = ['bank_snapshot'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'reserved_at_utc' => UtcImmutableDateTime::class,
            'transfer_deadline_at_utc' => UtcImmutableDateTime::class,
            'payer_no_transfer_at_utc' => UtcImmutableDateTime::class,
            'closed_at_utc' => UtcImmutableDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $reservation): void {
            if (
                $reservation->status !== 'reserved'
                || $reservation->payer_no_transfer_at_utc !== null
                || $reservation->closed_at_utc !== null
                || $reservation->closed_by !== null
                || $reservation->closure_reason !== null
                || $reservation->amount_minor < 1
                || $reservation->amount_minor > 99999999
                || (int) $reservation->payer_user_id
                    === (int) $reservation->recipient_user_id
                || ! $reservation->reserved_at_utc
                || ! $reservation->transfer_deadline_at_utc
                || $reservation->transfer_deadline_at_utc
                    <= $reservation->reserved_at_utc
            ) {
                throw new DomainException(
                    'Invalid transfer reservation.'
                );
            }
        });

        static::updating(function (self $reservation): void {
            if ($reservation->getOriginal('status') !== 'reserved') {
                throw new DomainException(
                    'Closed reservation history is immutable.'
                );
            }

            if ($reservation->isDirty('payer_no_transfer_at_utc')) {
                if (
                    $reservation->getOriginal('payer_no_transfer_at_utc') !== null
                    || ! $reservation->payer_no_transfer_at_utc
                    || $reservation->payer_no_transfer_at_utc < $reservation->reserved_at_utc
                    || array_diff(
                        array_keys($reservation->getDirty()),
                        ['payer_no_transfer_at_utc', 'updated_at']
                    )
                ) {
                    throw new DomainException('Invalid payer confirmation.');
                }

                return;
            }

            $allowed = [
                'status',
                'closed_at_utc',
                'closed_by',
                'closure_reason',
                'updated_at',
            ];

            if (array_diff(
                array_keys($reservation->getDirty()),
                $allowed
            )) {
                throw new DomainException(
                    'Reservation identity and amount are immutable.'
                );
            }

            if (
                ! in_array(
                    $reservation->status,
                    ['proof_submitted', 'verified_no_transfer'],
                    true
                )
                || ! $reservation->closed_at_utc
                || $reservation->closed_at_utc
                    < $reservation->reserved_at_utc
                || ! $reservation->closed_by
                || trim((string) $reservation->closure_reason) === ''
                || mb_strlen($reservation->closure_reason) > 500
            ) {
                throw new DomainException(
                    'Invalid reservation closure.'
                );
            }

            if (
                $reservation->status === 'verified_no_transfer'
                && ! $reservation->payer_no_transfer_at_utc
            ) {
                throw new DomainException('Payer confirmation is required.');
            }

            $expectedActor = $reservation->status === 'proof_submitted'
                ? $reservation->payer_user_id
                : $reservation->recipient_user_id;

            if ((int) $reservation->closed_by !== (int) $expectedActor) {
                throw new DomainException(
                    'Invalid reservation closure actor.'
                );
            }
        });

        static::deleting(function (): void {
            throw new DomainException(
                'Transfer reservation history cannot be deleted.'
            );
        });
    }
}
