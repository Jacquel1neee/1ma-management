<?php

namespace Tests\Support;

use App\Models\User;
use App\Models\UserRolePermission;
use App\Services\ActiveRoleContext;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

trait InteractsWithActiveRoles
{
    protected function activateRole(
        User $user,
        ?string $role = null
    ): void {
        $this->actingAs($user);

        $role ??= app(ActiveRoleContext::class)
            ->defaultRole($user);

        $context = [
            'user_id' => $user->getKey(),
            'role' => $role,
        ];

        $key = config('active-role.session_key');

        $session = new Store(
            'active-role-test',
            new ArraySessionHandler(120)
        );

        $session->start();
        $session->put($key, $context);

        $request = app('request');

        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('active_role', $role);

        $this->withSession([$key => $context]);
    }

    protected function grantRolePermissions(
        User $user,
        string|array $permissions,
        string $role = 'coach'
    ): void {
        $assignedRole = Role::findByName($role, 'web');

        foreach ((array) $permissions as $name) {
            $permission = Permission::findByName(
                $name,
                'web'
            );

            $grant = new UserRolePermission;

            $grant->forceFill([
                'user_id' => $user->id,
                'role_id' => $assignedRole->id,
                'permission_id' => $permission->id,
            ]);

            $grant->saveOrFail();
        }
    }
}
