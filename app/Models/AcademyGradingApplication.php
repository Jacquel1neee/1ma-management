<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyGradingApplication extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_grading_applications';

    protected $guarded = ['*'];
}
