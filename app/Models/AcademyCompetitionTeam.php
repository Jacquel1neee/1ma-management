<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyCompetitionTeam extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'minimum_members' => 'integer',
            'maximum_members' => 'integer',
        ];
    }
}
