<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AcademyOutgoingSubmission extends Model
{
    use BelongsToOrganization;

    protected $table = 'academy_outgoing_submissions';

    protected $guarded = ['*'];

    protected $hidden = [
        'bank_account_snapshot',
        'proof_path',
        'proof_sha256',
    ];

    protected function casts(): array
    {
        return [
            'bank_account_snapshot' => 'encrypted:array',
            'amount_minor' => 'integer',
            'actual_received_minor' => 'integer',
            'transferred_on' => 'date',
            'reviewed_at_utc' => 'datetime',
        ];
    }
}
