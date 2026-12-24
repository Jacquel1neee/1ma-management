<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformDashboardViewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->seed(RolePermissionSeeder::class);

        config([
            'platform.monitoring_enabled' => true,
            'organization.authorization_enabled' => true,
        ]);
    }

    private function activateDeveloper(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole('developer');

        $this->actingAs($user)->withSession([
            config('platform.session_key') => [
                'user_id' => $user->id,
                'role' => 'developer',
            ],
        ]);

        return $user;
    }

    public function test_platform_dashboard_renders_independent_view(): void
    {
        $this->activateDeveloper();

        $this->get('/platform/dashboard')
            ->assertOk()
            ->assertViewIs('platform.dashboard')
            ->assertSee('System Overview')
            ->assertSee('Developer')
            ->assertSee('Read-only')
            ->assertSee('Not connected')
            ->assertSee('Leave Platform')
            ->assertDontSee('Student Management')
            ->assertDontSee('Payroll Management')
            ->assertSessionMissing(
                config('active-role.session_key')
            )
            ->assertSessionMissing(
                config('organization.session_key')
            );
    }

    public function test_platform_dashboard_is_not_cached(): void
    {
        $this->activateDeveloper();

        $response = $this->get('/platform/dashboard');

        $response->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_platform_json_response_is_preserved(): void
    {
        $this->activateDeveloper();

        $this->getJson('/platform/dashboard')
            ->assertOk()
            ->assertJsonPath('context', 'platform')
            ->assertJsonPath('monitoring', 'pending');
    }

    public function test_developer_without_platform_session_cannot_view_dashboard(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole('developer');

        $this->actingAs($user)
            ->get('/platform/dashboard')
            ->assertForbidden();
    }

    public function test_disabled_monitoring_blocks_html_dashboard(): void
    {
        $this->activateDeveloper();

        config(['platform.monitoring_enabled' => false]);

        $this->get('/platform/dashboard')
            ->assertForbidden();
    }
}
