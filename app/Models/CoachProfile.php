<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CoachProfile extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'chinese_name',
        'phone',
        'belt_rank',
        'dan',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'date',
            'dan' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CoachProfile $coach) {
            $coach->uuid ??= (string) Str::uuid();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
