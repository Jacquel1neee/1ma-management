<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyPayment extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_payments';

    protected $guarded = ['*'];
}
