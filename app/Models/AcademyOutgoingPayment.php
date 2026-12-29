<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyOutgoingPayment extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_outgoing_payments';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'received_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException(
            'Confirmed outgoing payments cannot be modified.'
        ));

        static::deleting(fn () => throw new \LogicException(
            'Confirmed outgoing payments cannot be deleted.'
        ));
    }
}
