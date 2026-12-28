<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyPaymentSubmission extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_payment_submissions';

    protected $guarded = ['*'];

    protected $hidden = [
        'bank_account_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'bank_account_snapshot' => 'encrypted:array',
            'actual_received_minor' => 'integer',
        ];
    }
}
