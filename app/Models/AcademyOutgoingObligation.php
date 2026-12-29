<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyOutgoingObligation extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_outgoing_obligations';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'total_minor' => 'integer',
            'issued_on' => 'date',
            'due_on' => 'date',
        ];
    }
}
