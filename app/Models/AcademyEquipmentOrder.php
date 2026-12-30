<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AcademyEquipmentOrder extends Model
{
    protected $table = 'academy_equipment_orders';

    protected $guarded = ['*'];

    protected $hidden = ['request_key'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'student_id' => 'integer',
            'ordered_by' => 'integer',
            'invoice_id' => 'integer',
            'total_minor' => 'integer',
            'total_quantity' => 'integer',
            'reserved_at_utc' => 'immutable_datetime',
            'cancelled_at_utc' => 'immutable_datetime',
        ];
    }

    public function scopeForOrganization(
        Builder $query,
        int $organizationId
    ): Builder {
        return $query->where(
            $this->qualifyColumn('organization_id'),
            $organizationId
        );
    }
}
