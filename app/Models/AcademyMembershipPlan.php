<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyMembershipPlan extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_membership_plans';

    protected $guarded = ['*'];
}
