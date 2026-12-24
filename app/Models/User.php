<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden([
    'password',
    'remember_token',
    'two_factor_secret',
    'two_factor_recovery_codes',
])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected $attributes = [
        'is_active' => true,
        'must_change_password' => false,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'deactivated_at' => 'datetime',
            'last_login_at' => 'datetime',
            'must_change_password' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'created_by'
        );
    }

    public function deactivatedBy(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'deactivated_by'
        );
    }

    public function createdUsers(): HasMany
    {
        return $this->hasMany(
            self::class,
            'created_by'
        );
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeInactive(Builder $query): Builder
    {
        return $query->where('is_active', false);
    }

    public function isActive(): bool
    {
        return $this->is_active === true;
    }

    public function isStaff(): bool
    {
        return $this->hasAnyRole([
            'developer',
            'owner',
            'admin',
            'coach',
        ]);
    }

    public function isDeveloper(): bool
    {
        return $this->hasRole('developer');
    }

    public function isOwner(): bool
    {
        return $this->hasRole('owner');
    }

    public function isManagement(): bool
    {
        return $this->hasAnyRole([
            'developer',
            'owner',
            'admin',
        ]);
    }

    public function rolePermissions(): HasMany
    {
        return $this->hasMany(UserRolePermission::class);
    }
}
