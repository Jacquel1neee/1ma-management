<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyPaymentAllocation extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_payment_allocations';

    protected $guarded = ['*'];
}
