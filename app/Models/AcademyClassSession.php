<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AcademyClassSession extends Model
{
    protected $guarded = ['*'];

    protected $hidden = [
        'rate_snapshot_minor',
    ];

    protected function casts(): array
    {
        return [
            'rate_snapshot_minor' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }
}
