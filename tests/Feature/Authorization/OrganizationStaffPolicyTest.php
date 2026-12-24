<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRolePermission;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationStaffService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffPolicyTest extends TestCase
{
    use RefreshDatabase;

    private Organization $a;

    private Organization $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
        ]);

        $this->a = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->b = new Organization;

        $this->b->forceFill([
            'name' => 'Security Test Academy',
            'slug' => 'security-test-academy',
            'student_code_prefix' => 'SEC',
            'is_active' => true,
        ])->saveOrFail();

        Route::middleware(['web', 'auth'])
            ->get('/_test/staff-policy/{target}', function (
                User $target
            ) {
                $actor = request()->user();

                $gate = Gate::forUser($actor);

                return response()->json([
                    'view' => $gate->allows(
                        'staff-policy.view', $target
                    ),
                    'update' => $gate->allows(
                        'staff-policy.update', $target
                    ),
                    'deactivate' => $gate->allows(
                        'staff-policy.change-status',
                        [$target, false]
                    ),
                    'reactivate' => $gate->allows(
                        'staff-policy.change-status',
                        [$target, true]
                    ),
                    'view_permissions' => $gate->allows(
                        'staff-policy.view-permissions',
                        $target
                    ),
                    'grant' => $gate->allows(
                        'staff-policy.assign-permission',
                        [$target, 'payroll.view-all', 'coach']
                    ),
                    'revoke' => $gate->allows(
                        'staff-policy.revoke-permission',
                        [$target, 'payroll.view-all', 'coach']
                    ),
                ]);
            });
    }

    private function assign(
        Organization $organization,
        User $user,
        string $role,
        bool $active = true
    ): OrganizationUserRole {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'is_active' => $active,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $assignment;
    }

    private function staff(
        Organization $organization,
        string $role
    ): User {
        $user = User::factory()->create();

        $this->assign($organization, $user, $role);

        return $user;
    }

    private function grant(
        OrganizationUserRole $assignment,
        string $permission
    ): void {
        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $assignment->id,
            'permission_id' => Permission::findByName(
                $permission,
                'web'
            )->id,
        ])->saveOrFail();
    }

    private function inspect(
        User $actor,
        User $target,
        string $role
    ) {
        return $this->actingAs($actor)
            ->withSession([
                config('organization.session_key') => [
                    'user_id' => $actor->id,
                    'organization_id' => $this->a->id,
                ],
                config('active-role.session_key') => [
                    'user_id' => $actor->id,
                    'role' => $role,
                ],
            ])
            ->getJson('/_test/staff-policy/'.$target->id)
            ->assertOk();
    }

    public function test_admin_can_manage_local_coach(): void
    {
        $admin = $this->staff($this->a, 'admin');
        $coach = $this->staff($this->a, 'coach');

        $this->inspect($admin, $coach, 'admin')
            ->assertJsonPath('view', true)
            ->assertJsonPath('update', true)
            ->assertJsonPath('deactivate', true)
            ->assertJsonPath('view_permissions', true)
            ->assertJsonPath('grant', true)
            ->assertJsonPath('revoke', false);
    }

    public function test_external_staff_is_denied(): void
    {
        $admin = $this->staff($this->a, 'admin');
        $external = $this->staff($this->b, 'coach');

        $external->assignRole('coach');

        $this->inspect($admin, $external, 'admin')
            ->assertExactJson([
                'view' => false,
                'update' => false,
                'deactivate' => false,
                'reactivate' => false,
                'view_permissions' => false,
                'grant' => false,
                'revoke' => false,
            ]);
    }

    public function test_external_owner_role_does_not_change_local_rank(): void
    {
        $admin = $this->staff($this->a, 'admin');
        $coach = $this->staff($this->a, 'coach');

        $this->assign($this->b, $coach, 'owner');

        $this->inspect($admin, $coach, 'admin')
            ->assertJsonPath('update', true)
            ->assertJsonPath('deactivate', true);
    }

    public function test_external_developer_role_cannot_elevate_actor(): void
    {
        $coach = $this->staff($this->a, 'coach');

        $this->assign($this->b, $coach, 'developer');

        $target = $this->staff($this->a, 'admin');

        $this->inspect($coach, $target, 'coach')
            ->assertJsonPath('view', false)
            ->assertJsonPath('update', false)
            ->assertJsonPath('grant', false);
    }

    public function test_forged_active_role_is_denied(): void
    {
        $coach = $this->staff($this->a, 'coach');

        $this->assign($this->b, $coach, 'developer');

        $target = $this->staff($this->a, 'coach');

        $this->inspect($coach, $target, 'developer')
            ->assertJsonPath('view', false)
            ->assertJsonPath('update', false)
            ->assertJsonPath('grant', false);
    }

    public function test_local_developer_is_protected(): void
    {
        $owner = $this->staff($this->a, 'owner');
        $developer = $this->staff($this->a, 'developer');

        $this->inspect($owner, $developer, 'owner')
            ->assertJsonPath('update', false)
            ->assertJsonPath('deactivate', false);
    }

    public function test_admin_cannot_manage_local_owner(): void
    {
        $admin = $this->staff($this->a, 'admin');
        $owner = $this->staff($this->a, 'owner');

        $this->inspect($admin, $owner, 'admin')
            ->assertJsonPath('update', false)
            ->assertJsonPath('deactivate', false);
    }

    public function test_staff_cannot_manage_self(): void
    {
        $admin = $this->staff($this->a, 'admin');

        $this->inspect($admin, $admin, 'admin')
            ->assertJsonPath('update', false)
            ->assertJsonPath('deactivate', false)
            ->assertJsonPath('grant', false);
    }

    public function test_external_owner_does_not_remove_last_owner_protection(): void
    {
        $developer = $this->staff($this->a, 'developer');
        $owner = $this->staff($this->a, 'owner');

        $this->staff($this->b, 'owner');

        $this->assertTrue(
            app(OrganizationStaffService::class)
                ->isLastActiveOwner($this->a->id, $owner)
        );

        $this->inspect($developer, $owner, 'developer')
            ->assertJsonPath('update', false)
            ->assertJsonPath('deactivate', false);
    }

    public function test_second_local_owner_does_not_authorize_developer(): void
    {
        $developer = $this->staff($this->a, 'developer');
        $owner = $this->staff($this->a, 'owner');

        $this->staff($this->a, 'owner');

        $this->assertFalse(
            app(OrganizationStaffService::class)
                ->isLastActiveOwner($this->a->id, $owner)
        );

        $this->inspect($developer, $owner, 'developer')
            ->assertJsonPath('deactivate', false);
    }

    public function test_external_custom_permission_cannot_be_revoked(): void
    {
        $admin = $this->staff($this->a, 'admin');
        $coach = $this->staff($this->a, 'coach');

        $external = $this->assign(
            $this->b, $coach, 'coach'
        );

        $this->grant($external, 'payroll.view-all');

        $this->inspect($admin, $coach, 'admin')
            ->assertJsonPath('revoke', false);
    }

    public function test_local_custom_permission_can_be_revoked(): void
    {
        $admin = $this->staff($this->a, 'admin');
        $coach = User::factory()->create();

        $assignment = $this->assign(
            $this->a, $coach, 'coach'
        );

        $this->grant($assignment, 'payroll.view-all');

        $this->inspect($admin, $coach, 'admin')
            ->assertJsonPath('revoke', true);
    }

    public function test_legacy_only_target_is_denied(): void
    {
        $admin = $this->staff($this->a, 'admin');

        $target = User::factory()->create();

        $target->assignRole('coach');

        $this->inspect($admin, $target, 'admin')
            ->assertJsonPath('view', false)
            ->assertJsonPath('update', false)
            ->assertJsonPath('grant', false);
    }

    public function test_inactive_actor_membership_is_denied(): void
    {
        $admin = User::factory()->create();

        $this->assign($this->a, $admin, 'admin', false);

        $coach = $this->staff($this->a, 'coach');

        $this->inspect($admin, $coach, 'admin')
            ->assertJsonPath('view', false)
            ->assertJsonPath('update', false)
            ->assertJsonPath('grant', false);
    }
}
