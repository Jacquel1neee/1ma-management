<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PlatformEntryExitTest extends TestCase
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

    private function makePlatformUser(
        array $roles = ['developer']
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole($roles);

        return $user;
    }

    public function test_guest_cannot_enter_platform(): void
    {
        $this->postJson('/platform/enter', [
            'password' => 'PlatformTest123!',
        ])->assertUnauthorized();
    }

    public function test_developer_can_enter_without_membership(): void
    {
        $user = $this->makePlatformUser();

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['user_id' => $user->id]
        );

        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'))
            ->assertSessionHas(
                config('platform.session_key'),
                [
                    'user_id' => $user->id,
                    'role' => 'developer',
                ]
            )
            ->assertSessionMissing(
                config('active-role.session_key')
            )
            ->assertSessionMissing(
                config('organization.session_key')
            );

        $this->getJson('/platform/dashboard')
            ->assertOk()
            ->assertJsonPath('context', 'platform')
            ->assertJsonPath('access', 'read-only');
    }

    public function test_owner_cannot_enter_platform(): void
    {
        $this->actingAs(
            $this->makePlatformUser(['owner'])
        )->postJson('/platform/enter', [
            'password' => 'PlatformTest123!',
        ])->assertForbidden();
    }

    public function test_admin_cannot_enter_platform(): void
    {
        $this->actingAs(
            $this->makePlatformUser(['admin'])
        )->postJson('/platform/enter', [
            'password' => 'PlatformTest123!',
        ])->assertForbidden();
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->actingAs($this->makePlatformUser())
            ->postJson('/platform/enter', [
                'password' => 'WrongPassword',
            ])
            ->assertForbidden()
            ->assertSessionMissing(
                config('platform.session_key')
            );
    }

    public function test_password_is_required(): void
    {
        $this->actingAs($this->makePlatformUser())
            ->postJson('/platform/enter', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_disabled_platform_rejects_entry(): void
    {
        config(['platform.monitoring_enabled' => false]);

        $this->actingAs($this->makePlatformUser())
            ->postJson('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertForbidden();
    }

    public function test_dashboard_requires_platform_context(): void
    {
        $this->actingAs($this->makePlatformUser())
            ->getJson('/platform/dashboard')
            ->assertForbidden();
    }

    public function test_platform_entry_works_in_organization_mode(): void
    {
        config(['organization.authorization_enabled' => true]);

        $this->actingAs($this->makePlatformUser())
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $this->getJson('/platform/dashboard')
            ->assertOk();
    }

    public function test_entering_platform_blocks_business_access(): void
    {
        $user = $this->makePlatformUser([
            'developer', 'admin', 'coach',
        ]);

        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $this->getJson('/admin/students')
            ->assertForbidden();

        $this->postJson('/account/switch-role', [
            'role' => 'admin',
            'password' => 'PlatformTest123!',
        ])->assertForbidden();
    }

    public function test_leaving_requires_correct_password(): void
    {
        $this->actingAs($this->makePlatformUser())
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $this->postJson('/platform/leave', [
            'password' => 'WrongPassword',
        ])
            ->assertForbidden()
            ->assertSessionHas(
                config('platform.session_key')
            );

        $this->getJson('/platform/dashboard')
            ->assertOk();
    }

    public function test_leaving_clears_platform_and_academy_context(): void
    {
        $user = $this->makePlatformUser([
            'developer', 'admin', 'coach',
        ]);

        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $this->post('/platform/leave', [
            'password' => 'PlatformTest123!',
        ])
            ->assertRedirect('/account/select-role')
            ->assertSessionMissing(
                config('platform.session_key')
            )
            ->assertSessionMissing(
                config('active-role.session_key')
            )
            ->assertSessionMissing(
                config('organization.session_key')
            );

        $this->getJson('/platform/dashboard')
            ->assertForbidden();

        $this->assertTrue($user->fresh()->hasRole('admin'));
        $this->assertTrue($user->fresh()->hasRole('coach'));
    }

    public function test_logout_remains_available_in_platform(): void
    {
        $this->actingAs($this->makePlatformUser())
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $this->post('/logout')
            ->assertRedirect()
            ->assertSessionMissing(
                config('platform.session_key')
            );

        $this->assertGuest();
    }

    public function test_revoked_developer_cannot_continue_monitoring(): void
    {
        $user = $this->makePlatformUser([
            'developer', 'admin',
        ]);

        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $user->removeRole('developer');

        $this->getJson('/platform/dashboard')
            ->assertForbidden();

        $this->getJson('/admin/students')
            ->assertForbidden();

        $this->post('/logout')
            ->assertRedirect();

        $this->assertGuest();
    }
}
