<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyBeltPromotion extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_belt_promotions';

    protected $guarded = ['*'];
}
