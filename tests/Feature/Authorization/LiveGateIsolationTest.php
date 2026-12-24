<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LiveGateIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        Route::middleware(['web', 'auth'])
            ->get('/__test/live-gate', function () {
                $user = auth()->user();

                return response()->json([
                    'role' => request()->attributes->get(
                        'active_role'
                    ),
                    'staff' => $user->can('staff.view'),
                    'payroll_own' => $user->can('payroll.view-own'),
                    'payroll_all' => $user->can('payroll.view-all'),
                ]);
            });
    }

    private function account(array $roles): User
    {
        $user = User::factory()->create([
            'password' => Hash::make('TestingPassword123!'),
        ]);

        $user->assignRole($roles);

        return $user;
    }

    public function test_spatie_union_gate_is_disabled(): void
    {
        $this->assertFalse(
            config('permission.register_permission_check_method')
        );
    }

    public function test_coach_cannot_borrow_developer_permissions(): void
    {
        $user = $this->account(['developer', 'coach']);

        $this->actingAs($user)
            ->getJson('/__test/live-gate')
            ->assertOk()
            ->assertJsonPath('role', 'coach')
            ->assertJsonPath('staff', false)
            ->assertJsonPath('payroll_own', true)
            ->assertJsonPath('payroll_all', false);
    }

    public function test_switching_changes_actual_gate_permissions(): void
    {
        $user = $this->account(['developer', 'admin', 'coach']);

        $this->actingAs($user)
            ->postJson('/account/switch-role', [
                'role' => 'developer',
                'password' => 'TestingPassword123!',
            ])
            ->assertOk();

        $this->getJson('/__test/live-gate')
            ->assertOk()
            ->assertJsonPath('role', 'developer')
            ->assertJsonPath('staff', false)
            ->assertJsonPath('payroll_all', false);

        $this->get('/admin/staff')->assertForbidden();

        $this->postJson('/account/switch-role', [
            'role' => 'admin',
            'password' => 'TestingPassword123!',
        ])->assertOk();

        $this->getJson('/__test/live-gate')
            ->assertOk()
            ->assertJsonPath('role', 'admin')
            ->assertJsonPath('staff', true)
            ->assertJsonPath('payroll_all', true);

        $this->get('/admin/staff')->assertOk();

        $this->postJson('/account/switch-role', [
            'role' => 'coach',
            'password' => 'TestingPassword123!',
        ])->assertOk();

        $this->get('/admin/staff')->assertForbidden();
    }

    public function test_legacy_direct_permission_cannot_bypass_gate(): void
    {
        $user = $this->account(['coach']);

        $user->givePermissionTo('payroll.view-all');

        $this->actingAs($user)
            ->getJson('/__test/live-gate')
            ->assertOk()
            ->assertJsonPath('payroll_all', false);
    }

    public function test_parent_cannot_borrow_staff_portal(): void
    {
        $user = $this->account(['coach', 'parent']);

        $this->actingAs($user)
            ->get('/member')
            ->assertOk();

        $this->get('/admin')->assertForbidden();

        $this->postJson('/account/switch-role', [
            'role' => 'coach',
            'password' => 'TestingPassword123!',
        ])->assertOk();

        $this->get('/admin')->assertOk();
        $this->get('/member')->assertForbidden();
    }

    public function test_revoked_active_role_loses_access(): void
    {
        $user = $this->account(['developer', 'coach']);

        $this->actingAs($user)
            ->postJson('/account/switch-role', [
                'role' => 'developer',
                'password' => 'TestingPassword123!',
            ])->assertOk();

        $user->removeRole('developer');

        $this->get('/admin')->assertForbidden();

        $this->get('/account/select-role')->assertOk();
    }

    public function test_role_switcher_requires_login(): void
    {
        $this->get('/account/select-role')
            ->assertRedirect(route('login'));
    }

    public function test_role_switcher_displays_assigned_roles(): void
    {
        $user = $this->account(['developer', 'coach']);

        $this->actingAs($user)
            ->get('/account/select-role')
            ->assertOk()
            ->assertSee('Developer')
            ->assertSee('Coach')
            ->assertDontSee('value="owner"', false);
    }
}
