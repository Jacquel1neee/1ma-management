<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyStudentMembership extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_student_memberships';

    protected $guarded = ['*'];
}
