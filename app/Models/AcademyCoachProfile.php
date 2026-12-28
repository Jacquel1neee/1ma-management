<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AcademyCoachProfile extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['rate_minor'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'rate_minor' => 'integer',
        ];
    }
}
