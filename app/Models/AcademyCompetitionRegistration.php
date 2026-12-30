<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyCompetitionRegistration extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['*'];

    protected $hidden = [
        'invoice_id',
        'weight_g',
        'fee_minor',
        'currency',
        'review_reason',
    ];

    protected function casts(): array
    {
        return [
            'fee_minor' => 'integer',
            'weight_g' => 'integer',
            'dan' => 'integer',
            'assigned_coach_profile_id' => 'integer',
        ];
    }
}
