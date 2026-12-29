<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyOutgoingReceiptEvent extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_outgoing_receipt_events';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'actual_received_minor' => 'integer',
            'occurred_at_utc' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException(
            'Outgoing receipt events cannot be modified.'
        ));

        static::deleting(fn () => throw new \LogicException(
            'Outgoing receipt events cannot be deleted.'
        ));
    }
}
