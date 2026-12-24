<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Permission\Models\Role;

class OrganizationUserRole extends Model
{
    protected $guarded = ['*'];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(
            OrganizationMembership::class,
            'membership_id'
        );
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function customPermissions(): HasMany
    {
        return $this->hasMany(
            OrganizationRolePermission::class
        );
    }
}
