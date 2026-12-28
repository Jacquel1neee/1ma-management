<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyInvoiceItem extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_invoice_items';

    protected $guarded = ['*'];
}
