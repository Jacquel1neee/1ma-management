<?php

namespace App\Models;

use App\Casts\UtcImmutableDateTime;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class AcademyOutgoingRetryAuthorization extends Model
{
    protected $table = 'academy_outgoing_retry_authorizations';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'maximum_minor' => 'integer',
            'authorized_at_utc' => UtcImmutableDateTime::class,
            'expires_at_utc' => UtcImmutableDateTime::class,
            'revoked_at_utc' => UtcImmutableDateTime::class,
            'consumed_at_utc' => UtcImmutableDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException(
                'Payment retry authorization history cannot be deleted.'
            );
        });

        static::updating(function (self $authorization): void {
            $allowed = [
                'revoked_at_utc',
                'consumed_at_utc',
                'replacement_submission_id',
                'updated_at',
            ];

            if (
                array_diff(
                    array_keys($authorization->getDirty()),
                    $allowed
                ) !== []
            ) {
                throw new LogicException(
                    'Original retry authorization details are immutable.'
                );
            }

            if (
                $authorization->getRawOriginal('revoked_at_utc')
                    !== null
                || $authorization->getRawOriginal('consumed_at_utc')
                    !== null
            ) {
                throw new LogicException(
                    'Closed retry authorization cannot be modified.'
                );
            }

            $revoked = $authorization->revoked_at_utc !== null;
            $consumed = $authorization->consumed_at_utc !== null;
            $replacement =
                $authorization->replacement_submission_id !== null;

            if (
                ($revoked && $consumed)
                || ($consumed !== $replacement)
            ) {
                throw new LogicException(
                    'Invalid retry authorization transition.'
                );
            }
        });
    }
}
