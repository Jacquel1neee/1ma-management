<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AcademyEquipmentProduct extends Model
{
    protected $table = 'academy_equipment_products';

    protected $guarded = ['*'];

    protected $hidden = ['image_path'];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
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
