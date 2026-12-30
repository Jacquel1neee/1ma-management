<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyGradingEvent extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_grading_events';

    protected $guarded = ['*'];
}
