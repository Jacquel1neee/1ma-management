<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformAuditService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PlatformLogoutAuditTest extends TestCase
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
    }

    private function account(
        string $role = 'developer'
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole($role);

        return $user;
    }

    private function enterPlatform(User $user): void
    {
        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));
    }

    public function test_platform_logout_is_audited(): void
    {
        $user = $this->account();

        $this->enterPlatform($user);

        $this->post('/logout')
            ->assertRedirect()
            ->assertSessionMissing(
                config('platform.session_key')
            );

        $this->assertGuest();

        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'platform_logged_out',
        ]);

        $this->assertDatabaseCount(
            'platform_audit_logs', 2
        );
    }

    public function test_normal_logout_is_not_platform_audit(): void
    {
        $user = $this->account('owner');

        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect();

        $this->assertGuest();

        $this->assertDatabaseCount(
            'platform_audit_logs', 0
        );
    }

    public function test_developer_without_platform_context_is_not_audited(): void
    {
        $user = $this->account();

        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect();

        $this->assertGuest();

        $this->assertDatabaseCount(
            'platform_audit_logs', 0
        );
    }

    public function test_revoked_developer_can_logout(): void
    {
        $user = $this->account();

        $this->enterPlatform($user);

        $user->removeRole('developer');

        $this->post('/logout')
            ->assertRedirect()
            ->assertSessionMissing(
                config('platform.session_key')
            );

        $this->assertGuest();

        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'platform_logged_out',
        ]);
    }

    public function test_audit_failure_does_not_prevent_logout(): void
    {
        $user = $this->account();

        $this->enterPlatform($user);

        $this->mock(PlatformAuditService::class)
            ->shouldReceive('recordLogout')
            ->once()
            ->andThrow(
                new \RuntimeException('Audit unavailable')
            );

        $this->post('/logout')
            ->assertRedirect()
            ->assertSessionMissing(
                config('platform.session_key')
            );

        $this->assertGuest();
    }

    public function test_mismatched_platform_identity_is_not_audited(): void
    {
        $user = $this->account();
        $other = $this->account();

        $this->actingAs($user)
            ->withSession([
                config('platform.session_key') => [
                    'user_id' => $other->id,
                    'role' => 'developer',
                ],
            ])
            ->post('/logout')
            ->assertRedirect();

        $this->assertGuest();

        $this->assertDatabaseCount(
            'platform_audit_logs', 0
        );
    }
}
