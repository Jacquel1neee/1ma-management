<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRolePermission;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffLiveHttpTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $admin;

    private User $coach;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
            'organization.staff_routes_enabled' => true,
        ]);

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->external = new Organization;

        $this->external->forceFill([
            'name' => 'External Academy',
            'slug' => 'external-http-academy',
            'student_code_prefix' => 'EXT',
            'is_active' => true,
        ])->saveOrFail();

        $this->admin = User::factory()->create();

        $this->coach = User::factory()->create();

        $this->outsider = User::factory()->create();

        $this->assign($this->local, $this->admin, 'admin');

        $this->assign($this->local, $this->coach, 'coach');

        $this->assign($this->external, $this->coach, 'coach');

        $this->assign($this->external, $this->outsider, 'coach');

        $this->select($this->admin, $this->local, 'admin');
    }

    private function assign(
        Organization $organization,
        User $user,
        string $role
    ): void {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'is_active' => true,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();
    }

    private function select(
        User $user,
        Organization $organization,
        string $role
    ): void {
        $this->actingAs($user)->withSession([
            config('organization.session_key') => [
                'user_id' => $user->id,
                'organization_id' => $organization->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    public function test_local_staff_details_render(): void
    {
        $this->get(route('admin.staff.edit', $this->coach))
            ->assertOk()
            ->assertSee($this->coach->name)
            ->assertSee('Organization membership')
            ->assertSee('name="organization_id"', false)
            ->assertDontSee(
                route('admin.staff.password.reset', $this->coach)
            );
    }

    public function test_external_staff_details_are_denied(): void
    {
        $this->get(route('admin.staff.edit', $this->outsider))
            ->assertForbidden();
    }

    public function test_creation_form_has_organization_context(): void
    {
        $this->get(route('admin.staff.create'))
            ->assertOk()
            ->assertSee('name="organization_id"', false)
            ->assertSee($this->local->name);
    }

    public function test_permission_editor_renders(): void
    {
        $this->get(route('admin.staff.permissions', [
            'staff' => $this->coach,
            'role' => 'coach',
        ]))
            ->assertOk()
            ->assertSee('name="organization_id"', false)
            ->assertSee($this->local->name);
    }

    public function test_missing_organization_context_is_denied(): void
    {
        $this->patch(route('admin.staff.status', $this->coach), [
            'active' => '0',
            'reason' => 'Test deactivation',
        ])->assertForbidden();

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $this->local->id,
            'user_id' => $this->coach->id,
            'is_active' => true,
        ]);
    }

    public function test_stale_organization_form_is_denied(): void
    {
        $this->patch(route('admin.staff.status', $this->coach), [
            'organization_id' => $this->external->id,
            'active' => '0',
            'reason' => 'Stale form',
        ])->assertForbidden();
    }

    public function test_local_deactivation_preserves_external_access(): void
    {
        $this->patch(route('admin.staff.status', $this->coach), [
            'organization_id' => $this->local->id,
            'active' => '0',
            'reason' => 'Local membership ended',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $this->local->id,
            'user_id' => $this->coach->id,
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $this->external->id,
            'user_id' => $this->coach->id,
            'is_active' => true,
        ]);

        $this->assertTrue($this->coach->fresh()->is_active);
    }

    public function test_global_name_update_is_denied(): void
    {
        $original = $this->coach->name;

        $this->patch(route('admin.staff.update', $this->coach), [
            'organization_id' => $this->local->id,
            'name' => 'Unauthorized name',
        ])->assertForbidden();

        $this->assertSame($original, $this->coach->fresh()->name);
    }

    public function test_external_permission_editor_is_denied(): void
    {
        $this->get(route('admin.staff.permissions', [
            'staff' => $this->outsider,
            'role' => 'coach',
        ]))->assertForbidden();
    }

    public function test_default_coach_cannot_manage_staff(): void
    {
        $this->select($this->coach, $this->local, 'coach');

        $this->get(route('admin.staff.edit', $this->admin))
            ->assertForbidden();
    }

    public function test_staff_routes_remain_locked_by_default(): void
    {
        config(['organization.staff_routes_enabled' => false]);

        $this->get(route('admin.staff.edit', $this->coach))
            ->assertForbidden();

        $this->get(route('admin.staff.create'))
            ->assertForbidden();
    }

    private function localAssignment(
        User $user,
        string $role
    ): OrganizationUserRole {
        return OrganizationUserRole::query()
            ->whereHas('membership', fn ($query) => $query->where('organization_id', $this->local->id)
                ->where('user_id', $user->id)
            )
            ->whereHas('role', fn ($query) => $query->where('name', $role)
                ->where('guard_name', 'web')
            )
            ->firstOrFail();
    }

    public function test_staff_creation_through_real_route(): void
    {
        $response = $this->post(route('admin.staff.store'), [
            'organization_id' => $this->local->id,
            'name' => 'HTTP Test Coach',
            'email' => 'http-coach@example.test',
            'role' => 'coach',
        ]);

        $response->assertCreated()
            ->assertSessionHasNoErrors();

        $user = User::query()
            ->where('email', 'http-coach@example.test')
            ->sole();

        $this->assertTrue($user->must_change_password);
        $this->assertTrue($user->is_active);
        $this->assertCount(0, $user->roles);

        $this->localAssignment($user, 'coach');

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $this->external->id,
            'user_id' => $user->id,
        ]);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control', '')
        );
    }

    public function test_staff_creation_rejects_stale_organization(): void
    {
        $this->post(route('admin.staff.store'), [
            'organization_id' => $this->external->id,
            'name' => 'Stale Coach',
            'email' => 'stale-coach@example.test',
            'role' => 'coach',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', [
            'email' => 'stale-coach@example.test',
        ]);
    }

    public function test_existing_external_account_cannot_be_claimed(): void
    {
        $before = $this->outsider->fresh();

        $this->post(route('admin.staff.store'), [
            'organization_id' => $this->local->id,
            'name' => 'Claimed Account',
            'email' => $before->email,
            'role' => 'coach',
        ])->assertRedirect()
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $this->local->id,
            'user_id' => $before->id,
        ]);

        $this->assertSame(
            $before->password,
            $this->outsider->fresh()->password
        );

        $this->assertSame(
            $before->name,
            $this->outsider->fresh()->name
        );
    }

    public function test_role_assignment_through_real_route(): void
    {
        $this->patch(
            route('admin.staff.roles.update', $this->coach),
            [
                'organization_id' => $this->local->id,
                'role' => 'admin',
                'operation' => 'assign',
            ]
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->localAssignment($this->coach, 'admin');

        $external = OrganizationMembership::query()
            ->where('organization_id', $this->external->id)
            ->where('user_id', $this->coach->id)
            ->sole();

        $this->assertSame(
            ['coach'],
            $external->assignedRoles()
                ->with('role')->get()->pluck('role.name')->all()
        );

        $this->assertCount(0, $this->coach->fresh()->roles);
    }

    public function test_role_removal_through_real_route(): void
    {
        $this->assign($this->local, $this->coach, 'admin');

        $assignment = $this->localAssignment(
            $this->coach, 'admin'
        );

        $this->patch(
            route('admin.staff.roles.update', $this->coach),
            [
                'organization_id' => $this->local->id,
                'role' => 'admin',
                'operation' => 'remove',
            ]
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('organization_user_roles', [
            'id' => $assignment->id,
        ]);

        $this->localAssignment($this->coach, 'coach');
    }

    public function test_role_write_rejects_stale_organization(): void
    {
        $this->patch(
            route('admin.staff.roles.update', $this->coach),
            [
                'organization_id' => $this->external->id,
                'role' => 'admin',
                'operation' => 'assign',
            ]
        )->assertForbidden();

        $this->assertDatabaseCount('organization_user_roles', 4);
    }

    public function test_external_role_write_is_denied(): void
    {
        $this->patch(
            route('admin.staff.roles.update', $this->outsider),
            [
                'organization_id' => $this->local->id,
                'role' => 'admin',
                'operation' => 'assign',
            ]
        )->assertForbidden();

        $this->assertDatabaseCount('organization_user_roles', 4);
    }

    public function test_permission_grant_through_real_route(): void
    {
        $assignment = $this->localAssignment(
            $this->coach, 'coach'
        );

        $this->patch(
            route('admin.staff.permissions.update', $this->coach),
            [
                'organization_id' => $this->local->id,
                'role' => 'coach',
                'permission' => 'payroll.view-all',
                'operation' => 'grant',
            ]
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue(
            $assignment->customPermissions()
                ->whereHas('permission', fn ($query) => $query->where('name', 'payroll.view-all')
                )->exists()
        );

        $this->assertDatabaseCount(
            'organization_role_permissions', 1
        );
    }

    public function test_permission_revoke_through_real_route(): void
    {
        $assignment = $this->localAssignment(
            $this->coach, 'coach'
        );

        $permission = Permission::findByName(
            'payroll.view-all', 'web'
        );

        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $assignment->id,
            'permission_id' => $permission->id,
            'granted_by' => $this->admin->id,
        ])->saveOrFail();

        $this->patch(
            route('admin.staff.permissions.update', $this->coach),
            [
                'organization_id' => $this->local->id,
                'role' => 'coach',
                'permission' => 'payroll.view-all',
                'operation' => 'revoke',
            ]
        )->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing(
            'organization_role_permissions',
            ['id' => $grant->id]
        );
    }

    public function test_permission_write_rejects_stale_organization(): void
    {
        $this->patch(
            route('admin.staff.permissions.update', $this->coach),
            [
                'organization_id' => $this->external->id,
                'role' => 'coach',
                'permission' => 'payroll.view-all',
                'operation' => 'grant',
            ]
        )->assertForbidden();

        $this->assertDatabaseCount(
            'organization_role_permissions', 0
        );
    }

    public function test_external_permission_write_is_denied(): void
    {
        $this->patch(
            route('admin.staff.permissions.update', $this->outsider),
            [
                'organization_id' => $this->local->id,
                'role' => 'coach',
                'permission' => 'payroll.view-all',
                'operation' => 'grant',
            ]
        )->assertForbidden();

        $this->assertDatabaseCount(
            'organization_role_permissions', 0
        );
    }

    public function test_global_password_reset_route_is_denied(): void
    {
        $before = $this->coach->fresh();

        $this->post(
            route('admin.staff.password.reset', $this->coach),
            [
                'organization_id' => $this->local->id,
                'password' => 'InvalidTestPassword123!',
            ]
        )->assertForbidden();

        $after = $this->coach->fresh();

        $this->assertSame($before->password, $after->password);
        $this->assertSame(
            $before->remember_token, $after->remember_token
        );
        $this->assertSame(
            $before->must_change_password,
            $after->must_change_password
        );
    }

    public function test_directory_links_to_local_staff_details(): void
    {
        $this->get(route('admin.staff.index'))
            ->assertOk()
            ->assertSee(
                route('admin.staff.edit', $this->coach),
                false
            )
            ->assertDontSee(
                route('admin.staff.edit', $this->outsider),
                false
            );
    }

    public function test_directory_hides_details_when_routes_locked(): void
    {
        config(['organization.staff_routes_enabled' => false]);

        $this->get(route('admin.staff.index'))
            ->assertOk()
            ->assertDontSee(
                route('admin.staff.edit', $this->coach),
                false
            );
    }
}
