<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyCompetitionTeamMember extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['*'];

    protected $hidden = [
        'weight_g',
    ];

    protected function casts(): array
    {
        return [
            'weight_g' => 'integer',
            'dan' => 'integer',
        ];
    }
}
