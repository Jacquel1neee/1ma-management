<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AcademyDeveloperGrant extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isEffective(): bool
    {
        return $this->revoked_at === null
            && $this->expires_at->isFuture();
    }
}
