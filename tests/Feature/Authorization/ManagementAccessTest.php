<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagementAccessTest extends TestCase
{
    use RefreshDatabase;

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

            $this->actingAs($user)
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

            $this->actingAs($user)
                ->get('/admin')
                ->assertForbidden();
        }
    }

    public function test_user_without_role_cannot_access_admin_panel(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_staff_is_redirected_to_admin_dashboard(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_parent_is_redirected_to_member_portal(): void
    {
        $user = User::factory()->create();

        $user->assignRole('parent');

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('member.dashboard'));
    }

    public function test_parent_can_access_member_portal(): void
    {
        $user = User::factory()->create();

        $user->assignRole('parent');

        $this->actingAs($user)
            ->get('/member')
            ->assertOk();
    }

    public function test_coach_cannot_access_member_portal_without_member_role(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->actingAs($user)
            ->get('/member')
            ->assertForbidden();
    }

    public function test_coach_can_also_have_parent_role(): void
    {
        $user = User::factory()->create();

        $user->assignRole(['coach', 'parent']);

        $this->actingAs($user)
            ->get('/admin')
            ->assertOk();

        $this->get('/member')
            ->assertOk();
    }

    public function test_coach_has_limited_payroll_permissions(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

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

        $this->assertFalse(
            $user->can('payments.approve')
        );

        $user->givePermissionTo('payments.approve');

        $this->assertTrue(
            $user->can('payments.approve')
        );

        $this->assertFalse(
            $user->can('payroll.view-all')
        );

        $user->revokePermissionTo('payments.approve');

        $this->assertFalse(
            $user->can('payments.approve')
        );
    }
}
