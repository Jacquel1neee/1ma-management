<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\StaffAuthorizationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class StaffAuthorizationTest extends TestCase
{
    use InteractsWithActiveRoles, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(
        string|array $roles,
        array $attributes = []
    ): User {
        $user = User::factory()->create($attributes);

        $user->assignRole($roles);

        return $user;
    }

    private function allowed(
        User $actor,
        string $ability,
        array $arguments = []
    ): bool {
        $this->activateRole($actor);

        if (in_array($ability, [
            'assign-permission',
            'revoke-permission',
        ], true)) {
            $arguments[] = 'coach';
        }

        return Gate::forUser($actor)->allows(
            'staff-policy.'.$ability,
            $arguments
        );
    }

    public function test_highest_role_determines_security_rank(): void
    {
        $user = $this->account([
            'coach',
            'admin',
            'developer',
        ]);

        $this->assertSame(
            400,
            app(StaffAuthorizationService::class)->rank($user)
        );
    }

    public function test_management_roles_can_view_staff(): void
    {
        foreach (['owner', 'admin'] as $role) {
            $actor = $this->account($role);

            $this->assertTrue(
                $this->allowed($actor, 'view-any')
            );
        }
    }

    public function test_default_coach_cannot_view_staff(): void
    {
        $coach = $this->account('coach');

        $this->assertFalse(
            $this->allowed($coach, 'view-any')
        );
    }

    public function test_coach_can_receive_staff_view_permission(): void
    {
        $coach = $this->account('coach');

        $this->grantRolePermissions($coach, 'staff.view');

        $this->assertTrue(
            $this->allowed($coach, 'view-any')
        );
    }

    public function test_member_cannot_manage_staff_even_with_direct_permission(): void
    {
        $parent = $this->account('parent');

        $this->grantRolePermissions($parent, [
            'staff.view',
            'staff.create-coach',
        ], 'parent');

        $this->assertFalse(
            $this->allowed($parent, 'view-any')
        );

        $this->assertFalse(
            $this->allowed($parent, 'create', ['coach'])
        );
    }

    public function test_inactive_management_account_cannot_act(): void
    {
        $admin = $this->account('admin', [
            'is_active' => false,
        ]);

        $this->assertFalse(
            $this->allowed($admin, 'view-any')
        );

        $this->assertFalse(
            $this->allowed($admin, 'create', ['coach'])
        );
    }

    public function test_temporary_password_account_cannot_manage_staff(): void
    {
        $admin = $this->account('admin', [
            'must_change_password' => true,
        ]);

        $this->assertFalse(
            $this->allowed($admin, 'view-any')
        );

        $this->assertFalse(
            $this->allowed($admin, 'create', ['admin'])
        );
    }

    public function test_management_can_create_coach_and_admin(): void
    {
        foreach (['owner', 'admin'] as $role) {
            $actor = $this->account($role);

            $this->assertTrue(
                $this->allowed($actor, 'create', ['coach'])
            );

            $this->assertTrue(
                $this->allowed($actor, 'create', ['admin'])
            );
        }
    }

    public function test_protected_roles_cannot_be_created_through_staff_module(): void
    {
        $developer = $this->account('developer');

        foreach (['developer', 'owner', 'unknown'] as $role) {
            $this->assertFalse(
                $this->allowed($developer, 'create', [$role])
            );
        }
    }

    public function test_default_coach_cannot_create_staff(): void
    {
        $coach = $this->account('coach');

        $this->assertFalse(
            $this->allowed($coach, 'create', ['coach'])
        );

        $this->assertFalse(
            $this->allowed($coach, 'create', ['admin'])
        );
    }

    public function test_delegated_coach_can_create_coach(): void
    {
        $coach = $this->account('coach');

        $this->grantRolePermissions($coach, 'staff.create-coach');

        $this->assertTrue(
            $this->allowed($coach, 'create', ['coach'])
        );
    }

    public function test_coach_cannot_create_admin_even_with_direct_permission(): void
    {
        $coach = $this->account('coach');

        $this->grantRolePermissions($coach, 'staff.create-admin');

        $this->assertFalse(
            $this->allowed($coach, 'create', ['admin'])
        );
    }

    public function test_developer_account_is_protected(): void
    {
        $target = $this->account('developer');

        foreach (['developer', 'owner', 'admin', 'coach'] as $role) {
            $actor = $this->account($role);

            $this->assertFalse(
                $this->allowed($actor, 'update', [$target])
            );

            $this->assertFalse(
                $this->allowed(
                    $actor,
                    'change-status',
                    [$target, false]
                )
            );
        }
    }

    public function test_admin_cannot_manage_owner(): void
    {
        $admin = $this->account('admin');

        $owner = $this->account('owner');

        $this->assertFalse(
            $this->allowed($admin, 'update', [$owner])
        );

        $this->assertFalse(
            $this->allowed(
                $admin,
                'change-status',
                [$owner, false]
            )
        );
    }

    public function test_developer_cannot_update_owner(): void
    {
        $developer = $this->account('developer');

        $owner = $this->account('owner');

        $this->assertFalse(
            $this->allowed($developer, 'update', [$owner])
        );
    }

    public function test_owner_can_manage_admin(): void
    {
        $owner = $this->account('owner');

        $admin = $this->account('admin');

        $this->assertTrue(
            $this->allowed($owner, 'update', [$admin])
        );

        $this->assertTrue(
            $this->allowed(
                $owner,
                'change-status',
                [$admin, false]
            )
        );
    }

    public function test_admin_can_manage_coach(): void
    {
        $admin = $this->account('admin');

        $coach = $this->account('coach');

        $this->assertTrue(
            $this->allowed($admin, 'update', [$coach])
        );

        $this->assertTrue(
            $this->allowed(
                $admin,
                'change-status',
                [$coach, false]
            )
        );
    }

    public function test_coach_cannot_manage_higher_rank_account(): void
    {
        $coach = $this->account('coach');

        $this->grantRolePermissions($coach, [
            'staff.update',
            'staff.manage-status',
        ]);

        $admin = $this->account('admin');

        $this->assertFalse(
            $this->allowed($coach, 'update', [$admin])
        );

        $this->assertFalse(
            $this->allowed(
                $coach,
                'change-status',
                [$admin, false]
            )
        );
    }

    public function test_staff_cannot_modify_own_account_through_staff_module(): void
    {
        foreach (['developer', 'owner', 'admin', 'coach'] as $role) {
            $actor = $this->account($role);

            $this->assertFalse(
                $this->allowed($actor, 'update', [$actor])
            );

            $this->assertFalse(
                $this->allowed(
                    $actor,
                    'change-status',
                    [$actor, false]
                )
            );

            $this->assertFalse(
                $this->allowed(
                    $actor,
                    'assign-permission',
                    [$actor, 'payroll.view-all']
                )
            );
        }
    }

    public function test_last_active_owner_cannot_be_deactivated(): void
    {
        $developer = $this->account('developer');

        $owner = $this->account('owner');

        $this->assertTrue(
            app(StaffAuthorizationService::class)
                ->isLastActiveOwner($owner)
        );

        $this->assertFalse(
            $this->allowed(
                $developer,
                'change-status',
                [$owner, false]
            )
        );
    }

    public function test_inactive_owner_does_not_count_as_active_owner(): void
    {
        $developer = $this->account('developer');

        $owner = $this->account('owner');

        $this->account('owner', [
            'is_active' => false,
        ]);

        $this->assertTrue(
            app(StaffAuthorizationService::class)
                ->isLastActiveOwner($owner)
        );

        $this->assertFalse(
            $this->allowed(
                $developer,
                'change-status',
                [$owner, false]
            )
        );
    }

    public function test_developer_cannot_deactivate_owner_even_with_multiple_owners(): void
    {
        $developer = $this->account('developer');

        $owner = $this->account('owner');

        $this->account('owner');

        $this->assertFalse(
            app(StaffAuthorizationService::class)
                ->isLastActiveOwner($owner)
        );

        $this->assertFalse(
            $this->allowed(
                $developer,
                'change-status',
                [$owner, false]
            )
        );
    }

    public function test_inactive_owner_cannot_be_reactivated_by_developer(): void
    {
        $developer = $this->account('developer');

        $owner = $this->account('owner', [
            'is_active' => false,
        ]);

        $this->assertFalse(
            $this->allowed(
                $developer,
                'change-status',
                [$owner, true]
            )
        );
    }

    public function test_management_can_assign_business_permissions(): void
    {
        $coach = $this->account('coach');

        foreach (['owner', 'admin'] as $role) {
            $actor = $this->account($role);

            foreach (['payments.approve', 'payroll.view-all'] as $permission) {
                $this->assertTrue(
                    $this->allowed(
                        $actor,
                        'assign-permission',
                        [$coach, $permission]
                    )
                );
            }
        }
    }

    public function test_delegated_coach_can_assign_permission_they_hold(): void
    {
        $actor = $this->account('coach');

        $target = $this->account('coach');

        $this->grantRolePermissions($actor, [
            'permissions.assign',
            'payments.approve',
        ]);

        $this->assertTrue(
            $this->allowed(
                $actor,
                'assign-permission',
                [$target, 'payments.approve']
            )
        );
    }

    public function test_delegated_coach_cannot_assign_permission_they_do_not_hold(): void
    {
        $actor = $this->account('coach');

        $target = $this->account('coach');

        $this->grantRolePermissions($actor, 'permissions.assign');

        $this->assertFalse(
            $this->allowed(
                $actor,
                'assign-permission',
                [$target, 'payroll.view-all']
            )
        );
    }

    public function test_coach_cannot_delegate_system_permissions(): void
    {
        $actor = $this->account('coach');

        $target = $this->account('coach');

        $restricted = [
            'staff.create-coach',
            'permissions.assign',
            'users.update',
            'settings.manage',
            'audit.view',
        ];

        $this->grantRolePermissions($actor, $restricted);

        foreach ($restricted as $permission) {
            $this->assertFalse(
                $this->allowed(
                    $actor,
                    'assign-permission',
                    [$target, $permission]
                )
            );
        }
    }

    public function test_coach_cannot_manage_target_with_broader_permissions(): void
    {
        $actor = $this->account('coach');

        $target = $this->account('coach');

        $this->grantRolePermissions($actor, [
            'staff.update',
            'staff.manage-status',
        ]);

        $this->grantRolePermissions($target, 'payroll.view-all');

        $this->assertFalse(
            $this->allowed($actor, 'update', [$target])
        );

        $this->assertFalse(
            $this->allowed(
                $actor,
                'change-status',
                [$target, false]
            )
        );
    }

    public function test_direct_permission_can_be_revoked_but_inherited_permission_cannot(): void
    {
        $admin = $this->account('admin');

        $coach = $this->account('coach');

        $this->grantRolePermissions($coach, 'payments.approve');

        $this->assertTrue(
            $this->allowed(
                $admin,
                'revoke-permission',
                [$coach, 'payments.approve']
            )
        );

        $this->assertFalse(
            $this->allowed(
                $admin,
                'revoke-permission',
                [$coach, 'attendance.view']
            )
        );
    }

    public function test_unknown_permission_is_rejected(): void
    {
        $admin = $this->account('admin');

        $coach = $this->account('coach');

        $this->assertFalse(
            $this->allowed(
                $admin,
                'assign-permission',
                [$coach, 'unknown.permission']
            )
        );
    }
}
