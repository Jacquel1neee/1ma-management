<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class Guardian extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'name',
        'chinese_name',
        'phone',
        'email',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Guardian $guardian) {
            $guardian->uuid ??= (string) Str::uuid();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class)
            ->withPivot([
                'relationship',
                'is_primary_contact',
                'is_emergency_contact',
                'portal_access_enabled',
            ])
            ->withTimestamps();
    }
}
