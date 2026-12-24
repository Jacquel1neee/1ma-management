<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationRoleHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Organization $organization;

    private OrganizationMembership $membership;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
        ]);

        $this->organization = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->user = User::factory()->create();

        $this->membership = new OrganizationMembership;

        $this->membership->forceFill([
            'organization_id' => $this->organization->id,
            'user_id' => $this->user->id,
            'is_active' => true,
        ])->saveOrFail();

        $this->assignOrganizationRole('coach');

        $this->actingAs($this->user);
    }

    private function assignOrganizationRole(string $role): void
    {
        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $this->membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();
    }

    public function test_organization_coach_can_access_dashboard(): void
    {
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSessionHas(
                config('active-role.session_key').'.role',
                'coach'
            );
    }

    public function test_role_api_only_lists_organization_roles(): void
    {
        $this->user->assignRole('developer');

        $this->getJson('/account/roles')
            ->assertOk()
            ->assertJsonPath('active_role', 'coach')
            ->assertJsonCount(1, 'available_roles')
            ->assertJsonPath('available_roles.0.name', 'coach');
    }

    public function test_role_selection_hides_legacy_roles(): void
    {
        $this->user->assignRole('developer');

        $this->get('/account/select-role')
            ->assertOk()
            ->assertSee('value="coach"', false)
            ->assertDontSee('value="developer"', false);
    }

    public function test_legacy_role_cannot_be_selected(): void
    {
        $this->user->assignRole('developer');

        $this->postJson('/account/switch-role', [
            'role' => 'developer',
            'password' => 'password',
        ])->assertForbidden();
    }

    public function test_organization_role_can_be_selected(): void
    {
        $this->assignOrganizationRole('admin');

        $this->postJson('/account/switch-role', [
            'role' => 'admin',
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('active_role', 'admin')
            ->assertSessionHas(
                config('active-role.session_key').'.role',
                'admin'
            );
    }

    public function test_role_switch_requires_correct_password(): void
    {
        $this->assignOrganizationRole('admin');

        $this->postJson('/account/switch-role', [
            'role' => 'admin',
            'password' => 'incorrect-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_inactive_membership_blocks_staff_portal(): void
    {
        $this->user->assignRole('developer');

        $this->membership->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->get(route('admin.dashboard'))
            ->assertForbidden();
    }

    public function test_revoked_role_blocks_staff_portal(): void
    {
        $this->get(route('admin.dashboard'))
            ->assertOk();

        $this->membership->assignedRoles()->delete();

        $this->get(route('admin.dashboard'))
            ->assertForbidden();
    }
}
