<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AcademyEquipmentVariant extends Model
{
    protected $table = 'academy_equipment_variants';

    protected $guarded = ['*'];

    protected $hidden = ['cost_minor'];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'cost_minor' => 'integer',
            'stock_on_hand' => 'integer',
            'stock_reserved' => 'integer',
            'low_stock_threshold' => 'integer',
            'is_active' => 'boolean',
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
