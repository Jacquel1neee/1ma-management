<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\ActiveRoleAuthorization;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeveloperBusinessIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => false,
            'organization.switching_enabled' => false,
            'platform.monitoring_enabled' => false,
        ]);

        Route::middleware(['web', 'auth'])
            ->get('/__test/developer-isolation', function () {
                $user = request()->user();
                $authorization = app(ActiveRoleAuthorization::class);

                return response()->json([
                    'role' => $authorization->role($user),
                    'staff' => $authorization->isStaff($user),
                    'management' => $authorization->isManagement($user),
                    'permissions' => $authorization->permissions($user),
                    'students_view' => Gate::forUser($user)->allows('students.view'),
                    'payments_view' => Gate::forUser($user)->allows('payments.view'),
                    'payroll_view' => Gate::forUser($user)->allows('payroll.view-all'),
                    'platform_view' => Gate::forUser($user)->allows('platform.health.view'),
                ]);
            });
    }

    private function account(array $roles): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole($roles);

        return $user;
    }

    private function activate(User $user, string $role): static
    {
        return $this->actingAs($user)->withSession([
            config('active-role.session_key') => [
                'user_id' => $user->getKey(),
                'role' => $role,
            ],
        ]);
    }

    public function test_developer_has_no_effective_business_permissions(): void
    {
        $user = $this->account(['developer']);

        $this->activate($user, 'developer')
            ->getJson('/__test/developer-isolation')
            ->assertOk()
            ->assertJson([
                'role' => 'developer',
                'staff' => false,
                'management' => false,
                'permissions' => [],
                'students_view' => false,
                'payments_view' => false,
                'payroll_view' => false,
                'platform_view' => false,
            ])
            ->assertJsonCount(0, 'permissions');
    }

    public function test_developer_cannot_access_admin_routes(): void
    {
        $user = $this->account(['developer']);

        $this->activate($user, 'developer');

        foreach ([
            '/admin',
            '/admin/students',
            '/admin/students/create',
            '/admin/staff',
            '/admin/staff/create',
        ] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_developer_cannot_submit_business_writes(): void
    {
        $user = $this->account(['developer']);

        $this->activate($user, 'developer');

        $this->postJson('/admin/students', [])
            ->assertForbidden();

        $this->postJson('/admin/staff', [])
            ->assertForbidden();
    }

    public function test_multiple_roles_do_not_expand_developer_access(): void
    {
        $user = $this->account([
            'developer',
            'owner',
            'admin',
            'coach',
        ]);

        $this->activate($user, 'developer')
            ->getJson('/__test/developer-isolation')
            ->assertOk()
            ->assertJson([
                'role' => 'developer',
                'staff' => false,
                'management' => false,
                'students_view' => false,
                'payments_view' => false,
                'payroll_view' => false,
            ])
            ->assertJsonCount(0, 'permissions');

        $this->get('/admin')->assertForbidden();
    }

    public function test_direct_business_permission_does_not_bypass_developer_isolation(): void
    {
        $user = $this->account(['developer']);

        $user->givePermissionTo('payments.view');

        $this->activate($user, 'developer')
            ->getJson('/__test/developer-isolation')
            ->assertOk()
            ->assertJsonPath('payments_view', false);
    }

    public function test_owner_retains_business_access(): void
    {
        $user = $this->account(['owner']);

        $this->activate($user, 'owner')
            ->getJson('/__test/developer-isolation')
            ->assertOk()
            ->assertJson([
                'staff' => true,
                'management' => true,
                'students_view' => true,
                'payments_view' => true,
                'platform_view' => false,
            ]);
    }

    public function test_developer_can_use_separately_assigned_coach_role(): void
    {
        $user = $this->account(['developer', 'coach']);

        $this->activate($user, 'coach')
            ->getJson('/__test/developer-isolation')
            ->assertOk()
            ->assertJson([
                'role' => 'coach',
                'staff' => true,
                'management' => false,
                'students_view' => true,
                'payments_view' => false,
                'payroll_view' => false,
                'platform_view' => false,
            ]);
    }
}
