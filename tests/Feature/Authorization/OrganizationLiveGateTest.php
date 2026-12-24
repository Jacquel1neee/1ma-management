<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRolePermission;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationLiveGateTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $user;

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

        Route::middleware(['web', 'auth'])
            ->get('/_test/organization-gate/{permission}', function (
                string $permission
            ) {
                abort_unless(Gate::allows($permission), 403);

                return response()->json(['allowed' => true]);
            });
    }

    private function assign(
        string $role
    ): OrganizationUserRole {
        $membership = new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $this->organization->id,
            'user_id' => $this->user->id,
            'is_active' => true,
        ])->saveOrFail();

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $assignment;
    }

    private function select(string $role): void
    {
        $this->actingAs($this->user);

        $this->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $this->user->id,
                'organization_id' => $this->organization->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $this->user->id,
                'role' => $role,
            ],
        ]);
    }

    public function test_valid_organization_permission_passes_gate(): void
    {
        $this->user->assignRole('coach');

        $this->assign('coach');

        $this->select('coach');

        $this->getJson(
            '/_test/organization-gate/attendance.view'
        )->assertOk();
    }

    public function test_legacy_role_without_membership_is_denied(): void
    {
        $this->user->assignRole('developer');

        $this->select('developer');

        $this->getJson(
            '/_test/organization-gate/staff.create-admin'
        )->assertForbidden();
    }

    public function test_legacy_developer_cannot_override_organization_coach(): void
    {
        $this->user->assignRole('developer');
        $this->user->assignRole('coach');

        $this->assign('coach');

        $this->select('developer');

        $this->getJson(
            '/_test/organization-gate/staff.create-admin'
        )->assertForbidden();
    }

    public function test_organization_custom_permission_passes_gate(): void
    {
        $this->user->assignRole('coach');

        $assignment = $this->assign('coach');

        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $assignment->id,
            'permission_id' => Permission::findByName(
                'payroll.view-all',
                'web'
            )->id,
        ])->saveOrFail();

        $this->select('coach');

        $this->getJson(
            '/_test/organization-gate/payroll.view-all'
        )->assertOk();
    }

    public function test_inactive_membership_is_denied_by_gate(): void
    {
        $this->user->assignRole('owner');

        $assignment = $this->assign('owner');

        $assignment->membership
            ->forceFill(['is_active' => false])
            ->saveOrFail();

        $this->select('owner');

        $this->getJson(
            '/_test/organization-gate/staff.create-admin'
        )->assertForbidden();
    }

    public function test_revoked_organization_role_is_denied_by_gate(): void
    {
        $this->user->assignRole('owner');

        $assignment = $this->assign('owner');

        $this->select('owner');

        $assignment->delete();

        $this->getJson(
            '/_test/organization-gate/staff.create-admin'
        )->assertForbidden();
    }

    public function test_forged_organization_session_is_denied(): void
    {
        $this->user->assignRole('owner');

        $this->assign('owner');

        $this->select('owner');

        $this->withSession([
            OrganizationContext::SESSION_KEY => [
                'user_id' => $this->user->id,
                'organization_id' => PHP_INT_MAX,
            ],
        ]);

        $this->getJson(
            '/_test/organization-gate/staff.create-admin'
        )->assertForbidden();
    }

    public function test_guest_cannot_access_organization_gate(): void
    {
        $this->getJson(
            '/_test/organization-gate/attendance.view'
        )->assertUnauthorized();
    }
}
