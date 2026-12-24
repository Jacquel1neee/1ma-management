<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Models\UserRolePermission;
use App\Services\ActiveRoleContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActiveRoleContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(array $roles): User
    {
        $user = User::factory()->create();

        $user->assignRole($roles);

        return $user;
    }

    private function context(): ActiveRoleContext
    {
        return app(ActiveRoleContext::class);
    }

    private function sessionFor(
        User $user,
        ?string $role = null
    ): Store {
        $session = new Store(
            'active-role-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        if ($role !== null) {
            $session->put(
                config('active-role.session_key'),
                [
                    'user_id' => $user->getKey(),
                    'role' => $role,
                ]
            );
        }

        return $session;
    }

    private function grant(
        User $user,
        string $role,
        string $permission
    ): void {
        $grant = new UserRolePermission;

        $grant->forceFill([
            'user_id' => $user->getKey(),
            'role_id' => Role::findByName($role, 'web')->id,
            'permission_id' => Permission::findByName(
                $permission,
                'web'
            )->id,
        ]);

        $grant->saveOrFail();
    }

    public function test_available_roles_are_assigned_roles(): void
    {
        $user = $this->account([
            'developer',
            'admin',
            'coach',
        ]);

        $this->assertEqualsCanonicalizing(
            ['developer', 'admin', 'coach'],
            $this->context()->availableRoles($user)->all()
        );
    }

    public function test_default_role_prefers_lower_rank(): void
    {
        $user = $this->account([
            'developer',
            'admin',
            'coach',
        ]);

        $this->assertSame(
            'coach',
            $this->context()->resolve(
                $user,
                $this->sessionFor($user)
            )
        );
    }

    public function test_single_role_is_selected_by_default(): void
    {
        $user = $this->account(['owner']);

        $this->assertSame(
            'owner',
            $this->context()->defaultRole($user)
        );
    }

    public function test_account_without_role_has_no_permissions(): void
    {
        $user = User::factory()->create();

        $session = $this->sessionFor($user);

        $this->assertNull(
            $this->context()->resolve($user, $session)
        );

        $this->assertTrue(
            $this->context()
                ->effectivePermissions($user, $session)
                ->isEmpty()
        );
    }

    public function test_coach_role_does_not_inherit_developer_permissions(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $session = $this->sessionFor($user, 'coach');

        $this->assertCount(
            20,
            $this->context()
                ->effectivePermissions($user, $session)
        );

        $this->assertTrue(
            $this->context()->allows(
                $user, $session, 'payroll.view-own'
            )
        );

        $this->assertFalse(
            $this->context()->allows(
                $user, $session, 'payroll.view-all'
            )
        );

        $this->assertFalse(
            $this->context()->allows(
                $user, $session, 'staff.create-admin'
            )
        );
    }

    public function test_developer_context_has_full_permissions(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->assertCount(
            77,
            $this->context()->effectivePermissions(
                $user,
                $this->sessionFor($user, 'developer')
            )
        );
    }

    public function test_unassigned_role_is_rejected(): void
    {
        $user = $this->account(['coach']);

        $session = $this->sessionFor($user, 'developer');

        $this->assertNull(
            $this->context()->resolve($user, $session)
        );

        $this->assertTrue(
            $this->context()
                ->effectivePermissions($user, $session)
                ->isEmpty()
        );
    }

    public function test_removed_role_is_rejected(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $session = $this->sessionFor($user, 'developer');

        $user->removeRole('developer');

        $this->assertNull(
            $this->context()->resolve($user, $session)
        );
    }

    public function test_context_cannot_be_reused_by_another_account(): void
    {
        $first = $this->account(['developer']);
        $second = $this->account(['developer']);

        $session = $this->sessionFor($first, 'developer');

        $this->assertNull(
            $this->context()->resolve($second, $session)
        );
    }

    public function test_malformed_session_context_is_rejected(): void
    {
        $user = $this->account(['developer']);

        $session = $this->sessionFor($user);

        $session->put(
            config('active-role.session_key'),
            'developer'
        );

        $this->assertNull(
            $this->context()->resolve($user, $session)
        );
    }

    public function test_custom_permission_is_isolated_to_role(): void
    {
        $user = $this->account([
            'coach',
            'parent',
        ]);

        $this->grant(
            $user,
            'coach',
            'payments.approve'
        );

        $this->assertTrue(
            $this->context()->allows(
                $user,
                $this->sessionFor($user, 'coach'),
                'payments.approve'
            )
        );

        $this->assertFalse(
            $this->context()->allows(
                $user,
                $this->sessionFor($user, 'parent'),
                'payments.approve'
            )
        );
    }

    public function test_legacy_direct_permission_is_not_inherited(): void
    {
        $user = $this->account(['coach']);

        $user->givePermissionTo('payroll.view-all');

        $this->assertFalse(
            $this->context()->allows(
                $user,
                $this->sessionFor($user, 'coach'),
                'payroll.view-all'
            )
        );
    }

    public function test_grant_for_unassigned_role_is_not_effective(): void
    {
        $user = $this->account(['coach']);

        $this->grant(
            $user,
            'developer',
            'payroll.view-all'
        );

        $this->assertTrue(
            $this->context()
                ->permissionsFor($user, 'developer')
                ->isEmpty()
        );
    }

    public function test_inactive_account_has_no_effective_permissions(): void
    {
        $user = $this->account(['developer']);

        $user->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->assertTrue(
            $this->context()
                ->permissionsFor($user, 'developer')
                ->isEmpty()
        );
    }

    public function test_temporary_password_account_has_no_effective_permissions(): void
    {
        $user = $this->account(['developer']);

        $user->forceFill([
            'must_change_password' => true,
        ])->saveOrFail();

        $this->assertNull(
            $this->context()->resolve(
                $user,
                $this->sessionFor($user, 'developer')
            )
        );

        $this->assertTrue(
            $this->context()
                ->permissionsFor($user, 'developer')
                ->isEmpty()
        );
    }

    public function test_duplicate_permissions_are_counted_once(): void
    {
        $user = $this->account(['coach']);

        $this->grant(
            $user,
            'coach',
            'payroll.view-own'
        );

        $this->assertCount(
            20,
            $this->context()
                ->permissionsFor($user, 'coach')
        );
    }

    public function test_role_portals_are_correct(): void
    {
        $this->assertSame(
            'admin',
            $this->context()->portal('coach')
        );

        $this->assertSame(
            'member',
            $this->context()->portal('parent')
        );

        $this->assertNull(
            $this->context()->portal(null)
        );
    }

    public function test_separate_sessions_can_have_different_roles(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $first = $this->sessionFor($user, 'developer');
        $second = $this->sessionFor($user, 'coach');

        $this->assertSame(
            'developer',
            $this->context()->resolve($user, $first)
        );

        $this->assertSame(
            'coach',
            $this->context()->resolve($user, $second)
        );
    }
}
