<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyCompetitionTeamResult extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'competition_date' => 'date',
            'participant_count' => 'integer',
        ];
    }

    public function isMedal(): bool
    {
        return in_array(
            $this->result,
            ['gold', 'silver', 'bronze'],
            true
        );
    }
}
