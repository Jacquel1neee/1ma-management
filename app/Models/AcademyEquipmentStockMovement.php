<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AcademyEquipmentStockMovement extends Model
{
    protected $table = 'academy_equipment_stock_movements';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'stock_delta' => 'integer',
            'reserved_delta' => 'integer',
            'stock_before' => 'integer',
            'stock_after' => 'integer',
            'reserved_before' => 'integer',
            'reserved_after' => 'integer',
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
