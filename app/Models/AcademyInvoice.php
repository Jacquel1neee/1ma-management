<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyInvoice extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_invoices';

    protected $guarded = ['*'];
}
