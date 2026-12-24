<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRolePermission;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Models\UserRolePermission;
use App\Services\AuditLogService;
use App\Services\OrganizationStaffPermissionService;
use App\Services\StaffPermissionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffPermissionTest extends TestCase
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
                '/_test/organization-staff-permission/{target}',
                function (Request $request, int $target) {
                    $data = $request->validate([
                        'role' => ['required', 'string'],
                        'permission' => ['required', 'string'],
                        'operation' => ['required', 'in:grant,revoke'],
                    ]);

                    app(OrganizationStaffPermissionService::class)
                        ->change(
                            $request->user(),
                            User::findOrFail($target),
                            $data['role'],
                            $data['permission'],
                            $data['operation'],
                            $request
                        );

                    return response()->json(['success' => true]);
                }
            );

        Route::middleware(['web', 'auth'])
            ->patch(
                '/_test/legacy-permission/{target}',
                function (Request $request, int $target) {
                    app(StaffPermissionService::class)->change(
                        $request->user(),
                        User::findOrFail($target),
                        'coach',
                        'payroll.view-all',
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
        string $operation = 'grant',
        string $permission = 'payroll.view-all',
        string $role = 'coach'
    ) {
        return $this->patchJson(
            '/_test/organization-staff-permission/'.$target->id,
            [
                'operation' => $operation,
                'permission' => $permission,
                'role' => $role,
            ]
        );
    }

    private function assignment(
        User $user,
        Organization $organization,
        string $role = 'coach'
    ): OrganizationUserRole {
        return $this->membership($user, $organization)
            ->assignedRoles()
            ->where('role_id', Role::findByName($role, 'web')->id)
            ->firstOrFail();
    }

    private function grantDirectly(
        User $user,
        Organization $organization,
        string $permission,
        string $role = 'coach'
    ): void {
        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $this->assignment($user, $organization, $role)->id,
            'permission_id' => Permission::findByName($permission, 'web')->id,
        ])->saveOrFail();
    }

    private function hasGrant(
        User $user,
        Organization $organization,
        string $permission = 'payroll.view-all',
        string $role = 'coach'
    ): bool {
        return $this->assignment($user, $organization, $role)
            ->customPermissions()
            ->where(
                'permission_id',
                Permission::findByName($permission, 'web')->id
            )
            ->exists();
    }

    public function test_grant_is_organization_specific(): void
    {
        $this->change($this->coach)->assertOk();

        $this->assertTrue(
            $this->hasGrant($this->coach, $this->local)
        );

        $this->assertFalse(
            $this->hasGrant($this->coach, $this->external)
        );

        $this->assertSame(0, UserRolePermission::count());
    }

    public function test_revoke_preserves_external_grant(): void
    {
        $this->grantDirectly(
            $this->coach, $this->local, 'payroll.view-all'
        );

        $this->grantDirectly(
            $this->coach, $this->external, 'payroll.view-all'
        );

        $this->change($this->coach, 'revoke')->assertOk();

        $this->assertFalse(
            $this->hasGrant($this->coach, $this->local)
        );

        $this->assertTrue(
            $this->hasGrant($this->coach, $this->external)
        );
    }

    public function test_external_grant_cannot_be_revoked_locally(): void
    {
        $this->grantDirectly(
            $this->coach, $this->external, 'payroll.view-all'
        );

        $this->change($this->coach, 'revoke')->assertForbidden();

        $this->assertTrue(
            $this->hasGrant($this->coach, $this->external)
        );
    }

    public function test_external_only_staff_is_not_found(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->external, 'coach');

        $this->change($target)->assertNotFound();

        $this->assertFalse(
            $this->hasGrant($target, $this->external)
        );
    }

    public function test_duplicate_grant_is_idempotent(): void
    {
        $this->change($this->coach)->assertOk();

        $count = AuditLog::count();

        $this->change($this->coach)->assertOk();

        $this->assertSame(1, OrganizationRolePermission::count());
        $this->assertSame($count, AuditLog::count());
    }

    public function test_default_permission_is_not_duplicated(): void
    {
        $count = AuditLog::count();

        $this->change(
            $this->coach, 'grant', 'attendance.view'
        )->assertOk();

        $this->assertSame(0, OrganizationRolePermission::count());
        $this->assertSame($count, AuditLog::count());
    }

    public function test_inherited_permission_cannot_be_revoked(): void
    {
        $this->change(
            $this->coach, 'revoke', 'attendance.view'
        )->assertForbidden();
    }

    public function test_unknown_permission_is_rejected(): void
    {
        $this->change(
            $this->coach, 'grant', 'invalid.permission'
        )->assertUnprocessable();
    }

    public function test_external_role_cannot_receive_local_grant(): void
    {
        $this->assign($this->coach, $this->external, 'admin');

        $this->change(
            $this->coach, 'grant', 'payroll.view-all', 'admin'
        )->assertUnprocessable();

        $this->assertSame(0, OrganizationRolePermission::count());
    }

    public function test_default_coach_cannot_grant_permission(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->local, 'coach');

        $this->select($this->coach, 'coach');

        $this->change($target)->assertForbidden();
    }

    public function test_self_grant_is_denied(): void
    {
        $this->change(
            $this->admin, 'grant', 'payroll.view-all', 'admin'
        )->assertForbidden();
    }

    public function test_developer_is_protected(): void
    {
        $target = User::factory()->create();

        $this->assign($target, $this->local, 'developer');

        $this->change(
            $target, 'grant', 'payroll.view-all', 'developer'
        )->assertForbidden();
    }

    public function test_grant_is_role_specific(): void
    {
        $this->assign($this->coach, $this->local, 'admin');

        $this->change($this->coach)->assertOk();

        $this->assertTrue(
            $this->hasGrant($this->coach, $this->local)
        );

        $this->assertFalse(
            $this->hasGrant(
                $this->coach,
                $this->local,
                'payroll.view-all',
                'admin'
            )
        );
    }

    public function test_audit_records_organization_and_role(): void
    {
        $this->change($this->coach)->assertOk();

        $audit = AuditLog::query()
            ->where('module', 'permissions')
            ->where('action', 'granted')
            ->latest('id')
            ->firstOrFail();

        $this->assertEquals(
            $this->local->id, $audit->organization_id
        );

        $this->assertEquals(
            $this->assignment($this->coach, $this->local)->id,
            $audit->subject_id
        );

        $this->assertSame('coach', $audit->new_values['role']);

        $this->assertSame(
            ['payroll.view-all'],
            $audit->new_values['granted_permissions']
        );
    }

    public function test_failed_audit_rolls_back_grant(): void
    {
        $this->mock(AuditLogService::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(new RuntimeException('Audit failure'));

        $this->change($this->coach)->assertStatus(500);

        $this->assertFalse(
            $this->hasGrant($this->coach, $this->local)
        );
    }

    public function test_failed_audit_rolls_back_revocation(): void
    {
        $this->grantDirectly(
            $this->coach, $this->local, 'payroll.view-all'
        );

        $this->mock(AuditLogService::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(new RuntimeException('Audit failure'));

        $this->change($this->coach, 'revoke')->assertStatus(500);

        $this->assertTrue(
            $this->hasGrant($this->coach, $this->local)
        );
    }

    public function test_legacy_service_is_locked_in_organization_mode(): void
    {
        $this->coach->assignRole('coach');

        $this->patchJson(
            '/_test/legacy-permission/'.$this->coach->id
        )->assertForbidden();

        $this->assertSame(0, UserRolePermission::count());
        $this->assertSame(0, OrganizationRolePermission::count());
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

        $this->assertSame(0, OrganizationRolePermission::count());
    }
}
