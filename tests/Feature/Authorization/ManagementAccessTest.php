<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class ManagementAccessTest extends TestCase
{
    use InteractsWithActiveRoles, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_guest_cannot_access_admin_panel(): void
    {
        $this->get('/admin')
            ->assertRedirect(route('login'));
    }

    public function test_staff_roles_can_access_admin_panel(): void
    {
        foreach ([
            'developer',
            'owner',
            'admin',
            'coach',
        ] as $role) {

            $user = User::factory()->create();

            $user->assignRole($role);

            $this->activateRole($user);

            $this
                ->get('/admin')
                ->assertOk();
        }
    }

    public function test_member_roles_cannot_access_admin_panel(): void
    {
        foreach ([
            'parent',
            'student',
            'customer',
        ] as $role) {

            $user = User::factory()->create();

            $user->assignRole($role);

            $this->activateRole($user);

            $this
                ->get('/admin')
                ->assertForbidden();
        }
    }

    public function test_user_without_role_cannot_access_admin_panel(): void
    {
        $user = User::factory()->create();

        $this->activateRole($user);

        $this
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_staff_is_redirected_to_admin_dashboard(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->activateRole($user);

        $this->activateRole($user);

        $this
            ->get('/dashboard')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_parent_is_redirected_to_member_portal(): void
    {
        $user = User::factory()->create();

        $user->assignRole('parent');

        $this->activateRole($user);

        $this
            ->get('/dashboard')
            ->assertRedirect(route('member.dashboard'));
    }

    public function test_parent_can_access_member_portal(): void
    {
        $user = User::factory()->create();

        $user->assignRole('parent');

        $this->activateRole($user);

        $this
            ->get('/member')
            ->assertOk();
    }

    public function test_coach_cannot_access_member_portal_without_member_role(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->activateRole($user);

        $this->activateRole($user);

        $this
            ->get('/member')
            ->assertForbidden();
    }

    public function test_coach_and_parent_portals_are_isolated(): void
    {
        $user = User::factory()->create();
        $user->assignRole(['coach', 'parent']);

        $this->activateRole($user, 'parent');

        $this->get('/admin')->assertForbidden();
        $this->get('/member')->assertOk();

        $this->activateRole($user, 'coach');

        $this->get('/admin')->assertOk();
        $this->get('/member')->assertForbidden();
    }

    public function test_coach_has_limited_payroll_permissions(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->activateRole($user);

        $this->assertTrue(
            $user->can('payroll.view-own')
        );

        $this->assertFalse(
            $user->can('payroll.view-all')
        );

        $this->assertFalse(
            $user->can('payroll.manage-rates')
        );
    }

    public function test_coach_cannot_create_admin_by_default(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->activateRole($user);

        $this->assertFalse(
            $user->can('staff.create-admin')
        );

        $this->assertFalse(
            $user->can('permissions.assign')
        );
    }

    public function test_admin_has_management_permissions(): void
    {
        $user = User::factory()->create();

        $user->assignRole('admin');

        $this->activateRole($user);

        $this->assertTrue(
            $user->can('staff.create-admin')
        );

        $this->assertTrue(
            $user->can('permissions.assign')
        );

        $this->assertTrue(
            $user->can('payroll.view-all')
        );
    }

    public function test_coach_can_receive_custom_permissions(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->activateRole($user);

        $this->assertFalse(
            $user->can('payments.approve')
        );

        $this->grantRolePermissions($user, 'payments.approve');

        $this->assertTrue(
            $user->can('payments.approve')
        );

        $this->assertFalse(
            $user->can('payroll.view-all')
        );

        $user->rolePermissions()->delete();

        $this->assertFalse(
            $user->can('payments.approve')
        );
    }
}
