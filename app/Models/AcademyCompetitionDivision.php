<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyCompetitionDivision extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'minimum_age' => 'integer',
            'maximum_age' => 'integer',
            'minimum_weight_g' => 'integer',
            'maximum_weight_g' => 'integer',
            'fee_minor' => 'integer',
        ];
    }
}
