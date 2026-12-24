<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformDeveloperAuthorization;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PlatformRequestIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'platform.monitoring_enabled' => true,
            'organization.authorization_enabled' => false,
            'organization.switching_enabled' => false,
            'organization.staff_routes_enabled' => false,
        ]);

        // Test-only endpoint. No production dashboard is exposed.
        Route::middleware(['web', 'auth'])
            ->get('/__test/platform-dashboard', function (
                Request $request
            ) {
                $authorization = app(
                    PlatformDeveloperAuthorization::class
                );

                abort_unless(
                    $authorization->allowsRequest(
                        $request,
                        'platform.health.view'
                    ),
                    403
                );

                return response()->json([
                    'platform_active' => $request->attributes->get('platform_active'),

                    'academy_role_session' => $request->session()->exists(
                        config('active-role.session_key')
                    ),

                    'academy_organization_session' => $request->session()->exists(
                        config('organization.session_key')
                    ),

                    'business_permission' => $authorization->allowsRequest(
                        $request,
                        'students.view'
                    ),
                ]);
            })
            ->name('platform.dashboard');
    }

    private function platformAccount(
        array $roles = ['developer']
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole($roles);

        return $user;
    }

    private function activatePlatform(User $user): void
    {
        $this->actingAs($user)->withSession([
            config('platform.session_key') => [
                'user_id' => $user->getKey(),
                'role' => 'developer',
            ],
        ]);
    }

    public function test_platform_request_does_not_restore_academy_context(): void
    {
        $user = $this->platformAccount([
            'developer', 'admin', 'coach',
        ]);

        $this->activatePlatform($user);

        $response = $this->getJson('/__test/platform-dashboard')
            ->assertOk()
            ->assertJsonPath('platform_active', true)
            ->assertJsonPath('academy_role_session', false)
            ->assertJsonPath('academy_organization_session', false)
            ->assertJsonPath('business_permission', false);

        $response->assertSessionMissing(
            config('active-role.session_key')
        );

        $response->assertSessionMissing(
            config('organization.session_key')
        );
    }

    public function test_platform_mode_blocks_business_reads(): void
    {
        $user = $this->platformAccount([
            'developer', 'admin', 'coach',
        ]);

        $this->activatePlatform($user);

        foreach ([
            '/admin',
            '/admin/students',
            '/admin/staff',
            '/organizations',
            '/account/roles',
        ] as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }

    public function test_platform_mode_blocks_business_writes(): void
    {
        $user = $this->platformAccount([
            'developer', 'admin',
        ]);

        $this->activatePlatform($user);

        foreach ([
            '/admin/students',
            '/admin/staff',
            '/organizations/switch',
            '/account/switch-role',
        ] as $url) {
            $this->postJson($url, [])->assertForbidden();
        }
    }

    public function test_developer_without_platform_session_is_denied(): void
    {
        $this->actingAs($this->platformAccount())
            ->getJson('/__test/platform-dashboard')
            ->assertForbidden();
    }

    public function test_owner_cannot_forge_platform_session(): void
    {
        $this->activatePlatform(
            $this->platformAccount(['owner'])
        );

        $this->getJson('/__test/platform-dashboard')
            ->assertForbidden();
    }

    public function test_revoked_developer_is_denied(): void
    {
        $user = $this->platformAccount([
            'developer', 'admin',
        ]);

        $this->activatePlatform($user);

        $user->removeRole('developer');

        $this->getJson('/__test/platform-dashboard')
            ->assertForbidden();

        $this->getJson('/admin/students')
            ->assertForbidden();
    }

    public function test_mixed_context_is_denied(): void
    {
        $user = $this->platformAccount([
            'developer', 'admin',
        ]);

        $this->activatePlatform($user);

        $this->withSession([
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => 'admin',
            ],
        ]);

        $this->getJson('/__test/platform-dashboard')
            ->assertForbidden();

        $this->getJson('/admin/students')
            ->assertForbidden();
    }

    public function test_disabled_platform_remains_fail_closed(): void
    {
        $user = $this->platformAccount([
            'developer', 'admin',
        ]);

        $this->activatePlatform($user);

        config(['platform.monitoring_enabled' => false]);

        $this->getJson('/__test/platform-dashboard')
            ->assertForbidden();

        $this->getJson('/admin/students')
            ->assertForbidden();
    }

    public function test_platform_is_independent_of_organization_authorization(): void
    {
        config([
            'organization.authorization_enabled' => true,
        ]);

        $user = $this->platformAccount();

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['user_id' => $user->id]
        );

        $this->activatePlatform($user);

        $this->getJson('/__test/platform-dashboard')
            ->assertOk()
            ->assertJsonPath('academy_role_session', false)
            ->assertJsonPath('academy_organization_session', false);

        $this->getJson('/admin/students')
            ->assertForbidden();
    }

    public function test_admin_without_platform_context_retains_access(): void
    {
        $user = $this->platformAccount(['admin']);

        $this->actingAs($user)
            ->get('/admin/students')
            ->assertOk();
    }
}
