<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class PlatformDeveloperAuthorization
{
    public function eligible(User $user): bool
    {
        $fresh = User::query()->find($user->getKey());

        return $fresh !== null
            && $fresh->isActive()
            && ! $fresh->must_change_password
            && $fresh->roles()
                ->where('guard_name', 'web')
                ->where('name', 'developer')
                ->exists();
    }

    public function permissions(User $user): Collection
    {
        if (! $this->eligible($user)) {
            return collect();
        }

        return collect(config('platform.technical_permissions', []))
            ->filter(fn ($permission) => is_string($permission)
                && str_starts_with($permission, 'platform.')
            )
            ->unique()
            ->values();
    }

    public function allows(User $user, string $permission): bool
    {
        return $this->permissions($user)
            ->containsStrict($permission);
    }

    public function allowsRequest(
        Request $request,
        string $permission
    ): bool {
        $user = $request->user();

        return $user instanceof User
            && $request->hasSession()
            && $request->attributes->get('platform_active') === true
            && app(PlatformContext::class)->resolve(
                $user,
                $request->session()
            )
            && $this->allows($user, $permission);
    }
}
