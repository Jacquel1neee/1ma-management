<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRolePermission;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OrganizationStaffRoleService;
use App\Services\StaffRoleService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffRoleTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $admin;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
        ]);

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->external = new Organization;

        $this->external->forceFill([
            'name' => 'External Academy',
            'slug' => 'external-academy',
            'student_code_prefix' => 'EXT',
            'is_active' => true,
        ])->saveOrFail();

        $this->admin = User::factory()->create();
        $this->coach = User::factory()->create();

        $this->assign($this->admin, $this->local, 'admin');
        $this->assign($this->coach, $this->local, 'coach');
        $this->assign($this->coach, $this->external, 'coach');

        Route::middleware(['web', 'auth'])
            ->patch(
                '/_test/organization-staff-role/{target}',
                function (Request $request, int $target) {
                    $data = $request->validate([
                        'role' => ['required', 'string'],
                        'assign' => ['required', 'boolean'],
                    ]);

                    app(OrganizationStaffRoleService::class)
                        ->change(
                            $request->user(),
                            User::findOrFail($target),
                            $data['role'],
                            (bool) $data['assign'],
                            $request
                        );

                    return response()->json(['success' => true]);
                }
            );

        Route::middleware(['web', 'auth'])
            ->patch(
                '/_test/legacy-staff-role/{target}',
                function (Request $request, int $target) {
                    app(StaffRoleService::class)->change(
                        $request->user(),
                        User::findOrFail($target),
                        'admin',
                        true,
                        $request
                    );

                    return response()->json(['success' => true]);
                }
            );

        $this->select($this->admin, 'admin');
    }

    private function assign(
        User $user,
        Organization $organization,
        string $role
    ): OrganizationMembership {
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

        return $membership;
    }

    private function select(User $user, string $role): void
    {
        $this->actingAs($user)->withSession([
            config('organization.session_key') => [
                'user_id' => $user->id,
                'organization_id' => $this->local->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function membership(
        User $user,
        Organization $organization
    ): OrganizationMembership {
        return OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }

    private function change(
        User $target,
        string $role = 'admin',
        bool $assign = true
    ) {
        return $this->patchJson(
            '/_test/organization-staff-role/'.$target->id,
            [
                'role' => $role,
                'assign' => $assign,
            ]
        );
    }

    private function hasRole(
        User $user,
        Organization $organization,
        string $role
    ): bool {
        return $this->membership($user, $organization)
            ->assignedRoles()
            ->where('role_id', Role::findByName($role, 'web')->id)
            ->exists();
    }

    private function grant(
        User $user,
        Organization $organization,
        string $role
    ): void {
        $assignment = $this->membership($user, $organization)
            ->assignedRoles()
            ->where('role_id', Role::findByName($role, 'web')->id)
            ->firstOrFail();

        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $assignment->id,
            'permission_id' => Permission::findByName('payroll.view-all', 'web')->id,
        ])->saveOrFail();
    }

    public function test_role_assignment_is_local(): void
    {
        $this->change($this->coach)->assertOk();

        $this->assertTrue(
            $this->hasRole($this->coach, $this->local, 'admin')
        );

        $this->assertFalse(
            $this->hasRole($this->coach, $this->external, 'admin')
        );

        $this->assertFalse(
            $this->coach->fresh()->hasRole('admin')
        );
    }

    public function test_role_removal_preserves_external_role(): void
    {
        $this->assign($this->coach, $this->local, 'admin');
        $this->assign($this->coach, $this->external, 'admin');

        $this->change(
            $this->coach, 'admin', false
        )->assertOk();

        $this->assertFalse(
            $this->hasRole($this->coach, $this->local, 'admin')
        );

        $this->assertTrue(
            $this->hasRole($this->coach, $this->external, 'admin')
        );
    }

    public function test_last_local_staff_role_is_protected(): void
    {
        $this->change(
            $this->coach, 'coach', false
        )->assertUnprocessable();

        $this->assertTrue(
            $this->hasRole($this->coach, $this->local, 'coach')
        );
    }

    public function test_removal_only_deletes_local_custom_grants(): void
    {
        $this->assign($this->coach, $this->local, 'admin');

        $this->grant($this->coach, $this->local, 'coach');
        $this->grant($this->coach, $this->external, 'coach');

        $externalAssignment = $this->membership(
            $this->coach, $this->external
        )->assignedRoles()
            ->where('role_id', Role::findByName('coach', 'web')->id)
            ->firstOrFail();

        $this->change(
            $this->coach, 'coach', false
        )->assertOk();

        $this->assertSame(1, OrganizationRolePermission::count());

        $this->assertSame(
            1, $externalAssignment->customPermissions()->count()
        );
    }

    public function test_external_only_staff_is_not_found(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->external, 'coach');

        $this->change($target)->assertNotFound();
    }

    public function test_default_coach_cannot_assign_roles(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->local, 'coach');

        $this->select($this->coach, 'coach');

        $this->change($target)->assertForbidden();
    }

    public function test_self_role_assignment_is_denied(): void
    {
        $this->change(
            $this->admin, 'coach'
        )->assertForbidden();
    }

    public function test_developer_role_cannot_be_assigned(): void
    {
        $this->change(
            $this->coach, 'developer'
        )->assertForbidden();
    }

    public function test_owner_role_cannot_be_assigned(): void
    {
        $this->change(
            $this->coach, 'owner'
        )->assertForbidden();
    }

    public function test_local_developer_is_protected(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->local, 'developer');

        $this->change($target)->assertForbidden();
    }

    public function test_duplicate_assignment_is_idempotent(): void
    {
        $this->change($this->coach)->assertOk();

        $count = AuditLog::count();

        $this->change($this->coach)->assertOk();

        $this->assertSame($count, AuditLog::count());

        $this->assertSame(
            2,
            $this->membership(
                $this->coach, $this->local
            )->assignedRoles()->count()
        );
    }

    public function test_role_change_does_not_modify_global_credentials(): void
    {
        $before = $this->coach->fresh();

        $this->change($this->coach)->assertOk();

        $after = $this->coach->fresh();

        $this->assertSame($before->password, $after->password);

        $this->assertSame(
            $before->remember_token, $after->remember_token
        );

        $this->assertSame(
            $before->is_active, $after->is_active
        );
    }

    public function test_role_audit_is_organization_specific(): void
    {
        $this->change($this->coach)->assertOk();

        $audit = AuditLog::query()
            ->where('module', 'staff')
            ->where('action', 'role_changed')
            ->latest('id')
            ->firstOrFail();

        $this->assertEquals(
            $this->local->id, $audit->organization_id
        );

        $this->assertSame(
            ['coach'], $audit->old_values['roles']
        );

        $this->assertSame(
            ['admin', 'coach'], $audit->new_values['roles']
        );
    }

    public function test_audit_failure_rolls_back_assignment(): void
    {
        $this->mock(AuditLogService::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(new RuntimeException('Audit failure'));

        $this->change($this->coach)->assertStatus(500);

        $this->assertFalse(
            $this->hasRole($this->coach, $this->local, 'admin')
        );
    }

    public function test_legacy_role_write_is_locked(): void
    {
        $this->coach->assignRole('coach');

        $this->patchJson(
            '/_test/legacy-staff-role/'.$this->coach->id
        )->assertForbidden();

        $this->assertFalse(
            $this->coach->fresh()->hasRole('admin')
        );
    }

    public function test_forged_organization_context_is_denied(): void
    {
        $this->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->external->id,
            ],
        ]);

        $this->change($this->coach)->assertForbidden();
    }
}
