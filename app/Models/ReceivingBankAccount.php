<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReceivingBankAccount extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['account_number', 'account_holder'];

    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'account_holder' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }
}
