<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class AcademyPaymentReceiptEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'actual_received_minor' => 'integer',
            'occurred_at_utc' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException(
                'Payment receipt history cannot be modified.'
            );
        });

        static::deleting(function (): never {
            throw new LogicException(
                'Payment receipt history cannot be deleted.'
            );
        });
    }
}
