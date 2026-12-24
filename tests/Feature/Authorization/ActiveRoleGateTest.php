<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\ActiveRoleGate;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ActiveRoleGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        // Use an isolated Gate instance without
        // Spatie's existing before callback.
        $gate = new \Illuminate\Auth\Access\Gate(
            $this->app,
            fn () => auth()->user()
        );

        $gate->before(
            fn (User $user, string $ability) => app(ActiveRoleGate::class)
                ->check($user, $ability)
        );

        $gate->define(
            'test-policy',
            fn (User $user) => true
        );

        $gate->define(
            'test-denied-policy',
            fn (User $user) => false
        );

        $gate->define(
            'payroll.view-all',
            fn (User $user) => true
        );

        Route::middleware('web')
            ->get('/__test/active-gate', function () use ($gate) {
                return response()->json([
                    'dashboard' => $gate->allows(
                        'dashboard.view'
                    ),
                    'staff' => $gate->allows(
                        'staff.view'
                    ),
                    'payroll_own' => $gate->allows(
                        'payroll.view-own'
                    ),
                    'payroll_all' => $gate->allows(
                        'payroll.view-all'
                    ),
                    'payment_approve' => $gate->allows(
                        'payments.approve'
                    ),
                    'family' => $gate->allows(
                        'family.view-own'
                    ),
                    'policy' => $gate->allows(
                        'test-policy'
                    ),
                    'denied_policy' => $gate->allows(
                        'test-denied-policy'
                    ),
                    'unknown' => $gate->allows(
                        'unknown.permission'
                    ),
                ]);
            });
    }

    private function account(array $roles): User
    {
        $user = User::factory()->create();

        $user->assignRole($roles);

        return $user;
    }

    private function context(
        User $user,
        string $role
    ): array {
        return [
            config('active-role.session_key') => [
                'user_id' => $user->getKey(),
                'role' => $role,
            ],
        ];
    }

    public function test_coach_cannot_inherit_developer_permissions(): void
    {
        $user = $this->account([
            'developer',
            'admin',
            'coach',
        ]);

        $this->actingAs($user)
            ->getJson('/__test/active-gate')
            ->assertOk()
            ->assertJsonPath('dashboard', true)
            ->assertJsonPath('staff', false)
            ->assertJsonPath('payroll_own', true)
            ->assertJsonPath('payroll_all', false)
            ->assertJsonPath('payment_approve', false);
    }

    public function test_developer_cannot_access_management_permissions(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->withSession(
                $this->context($user, 'developer')
            )
            ->getJson('/__test/active-gate')
            ->assertOk()
            ->assertJsonPath('dashboard', false)
            ->assertJsonPath('staff', false)
            ->assertJsonPath('payroll_all', false)
            ->assertJsonPath('payment_approve', false);
    }

    public function test_parent_cannot_inherit_staff_permissions(): void
    {
        $user = $this->account([
            'admin',
            'parent',
        ]);

        $this->actingAs($user)
            ->withSession(
                $this->context($user, 'parent')
            )
            ->getJson('/__test/active-gate')
            ->assertOk()
            ->assertJsonPath('dashboard', false)
            ->assertJsonPath('staff', false)
            ->assertJsonPath('payroll_all', false)
            ->assertJsonPath('family', true);
    }

    public function test_legacy_direct_permission_is_denied(): void
    {
        $user = $this->account(['coach']);

        $user->givePermissionTo(
            'payments.approve'
        );

        $this->actingAs($user)
            ->getJson('/__test/active-gate')
            ->assertOk()
            ->assertJsonPath('payment_approve', false);
    }

    public function test_unassigned_role_is_denied(): void
    {
        $user = $this->account(['coach']);

        $this->actingAs($user)
            ->withSession(
                $this->context($user, 'developer')
            )
            ->getJson('/__test/active-gate')
            ->assertOk()
            ->assertJsonPath('dashboard', false)
            ->assertJsonPath('staff', false)
            ->assertJsonPath('payroll_own', false)
            ->assertJsonPath('payroll_all', false);
    }

    public function test_existing_policy_abilities_are_preserved(): void
    {
        $user = $this->account(['coach']);

        $this->actingAs($user)
            ->getJson('/__test/active-gate')
            ->assertOk()
            ->assertJsonPath('policy', true)
            ->assertJsonPath('denied_policy', false)
            ->assertJsonPath('unknown', false);
    }

    public function test_missing_context_denies_registered_permission(): void
    {
        $user = $this->account(['developer']);

        $this->assertFalse(
            app(ActiveRoleGate::class)
                ->check($user, 'payroll.view-all')
        );
    }

    public function test_unknown_ability_returns_null(): void
    {
        $user = $this->account(['developer']);

        $this->assertNull(
            app(ActiveRoleGate::class)
                ->check($user, 'unknown.permission')
        );
    }
}
