<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PlatformRoleSwitcherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->seed(RolePermissionSeeder::class);

        config([
            'platform.monitoring_enabled' => true,
            'organization.authorization_enabled' => false,
            'organization.switching_enabled' => false,
        ]);
    }

    private function makeAccount(array $roles): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole($roles);

        return $user;
    }

    public function test_developer_has_separate_platform_entry(): void
    {
        $user = $this->makeAccount([
            'developer', 'admin', 'coach',
        ]);

        $this->actingAs($user)
            ->get('/account/select-role')
            ->assertOk()
            ->assertSee('Platform Access')
            ->assertSee('Enter Platform')
            ->assertSee('Academy Access')
            ->assertSee('value="admin"', false)
            ->assertSee('value="coach"', false)
            ->assertDontSee('value="developer"', false);
    }

    public function test_platform_only_account_can_select_platform(): void
    {
        config([
            'organization.authorization_enabled' => true,
        ]);

        $user = $this->makeAccount(['developer']);

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['user_id' => $user->id]
        );

        $this->actingAs($user)
            ->get('/account/select-role')
            ->assertOk()
            ->assertSee('Enter Platform')
            ->assertDontSee(
                'No roles are assigned to this account.'
            );
    }

    public function test_owner_does_not_see_platform_entry(): void
    {
        $this->actingAs(
            $this->makeAccount(['owner'])
        )->get('/account/select-role')
            ->assertOk()
            ->assertDontSee('Enter Platform');
    }

    public function test_admin_does_not_see_platform_entry(): void
    {
        $this->actingAs(
            $this->makeAccount(['admin'])
        )->get('/account/select-role')
            ->assertOk()
            ->assertDontSee('Enter Platform');
    }

    public function test_disabled_platform_hides_entry(): void
    {
        config(['platform.monitoring_enabled' => false]);

        $this->actingAs(
            $this->makeAccount(['developer', 'admin'])
        )->get('/account/select-role')
            ->assertOk()
            ->assertDontSee('Enter Platform');
    }

    public function test_legacy_developer_switch_is_rejected(): void
    {
        $this->actingAs(
            $this->makeAccount(['developer', 'admin'])
        )->postJson('/account/switch-role', [
            'role' => 'developer',
            'password' => 'PlatformTest123!',
        ])->assertForbidden();
    }

    public function test_academy_role_api_excludes_developer(): void
    {
        $this->actingAs(
            $this->makeAccount(['developer', 'admin'])
        )->getJson('/account/roles')
            ->assertOk()
            ->assertJsonCount(1, 'available_roles')
            ->assertJsonPath(
                'available_roles.0.name',
                'admin'
            );
    }

    public function test_separately_assigned_admin_role_remains_available(): void
    {
        $this->actingAs(
            $this->makeAccount([
                'developer', 'admin', 'coach',
            ])
        )->postJson('/account/switch-role', [
            'role' => 'admin',
            'password' => 'PlatformTest123!',
        ])
            ->assertOk()
            ->assertJsonPath('active_role', 'admin');

        $this->get('/admin/students')
            ->assertOk();
    }
}
