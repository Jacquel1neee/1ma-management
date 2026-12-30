<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AcademyEquipmentEnquiry extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'student_id' => 'integer',
            'variant_id' => 'integer',
            'requested_by' => 'integer',
            'quantity' => 'integer',
            'quoted_unit_minor' => 'integer',
            'quoted_total_minor' => 'integer',
            'quote_version' => 'integer',
            'submitted_at_utc' => 'immutable_datetime',
            'quoted_at_utc' => 'immutable_datetime',
            'responded_at_utc' => 'immutable_datetime',
            'cancelled_at_utc' => 'immutable_datetime',
        ];
    }

    public function scopeForOrganization(
        Builder $query,
        int $organizationId
    ): Builder {
        return $query->where('organization_id', $organizationId);
    }
}
