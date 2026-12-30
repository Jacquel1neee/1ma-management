<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AcademyEquipmentPreorder extends Model
{
    protected $guarded = ['*'];

    protected $hidden = [
        'request_key',
        'cart_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'student_id' => 'integer',
            'ordered_by' => 'integer',
            'total_minor' => 'integer',
            'total_quantity' => 'integer',
            'invoice_id' => 'integer',
            'ordered_at_utc' => 'immutable_datetime',
            'cancelled_at_utc' => 'immutable_datetime',
        ];
    }

    public function scopeForOrganization(
        Builder $query,
        int $organizationId
    ): Builder {
        return $query->where(
            'organization_id',
            $organizationId
        );
    }
}
