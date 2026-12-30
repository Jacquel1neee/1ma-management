<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AcademyEquipmentOrderItem extends Model
{
    protected $table = 'academy_equipment_order_items';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'order_id' => 'integer',
            'variant_id' => 'integer',
            'quantity' => 'integer',
            'unit_price_minor' => 'integer',
            'line_total_minor' => 'integer',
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
