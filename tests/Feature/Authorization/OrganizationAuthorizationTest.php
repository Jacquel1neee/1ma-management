<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $main;

    private Organization $other;

    private User $user;

    private Store $session;

    private OrganizationAuthorization $authorization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->main = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $this->other = new Organization;

        $this->other->forceFill([
            'name' => 'Test Organization B',
            'slug' => 'authorization-test-b',
            'student_code_prefix' => 'TEST',
            'is_active' => true,
        ])->saveOrFail();

        $this->user = User::factory()->create();

        $this->session = new Store(
            'organization-authorization-test',
            new ArraySessionHandler(120)
        );

        $this->session->start();

        $this->authorization = app(
            OrganizationAuthorization::class
        );
    }

    private function assign(
        Organization $organization,
        string $role
    ): OrganizationUserRole {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $this->user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $organization->id,
                'user_id' => $this->user->id,
                'is_active' => true,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $assignment;
    }

    private function select(
        Organization $organization,
        string $role
    ): void {
        $this->session->put(
            OrganizationContext::SESSION_KEY,
            [
                'user_id' => $this->user->id,
                'organization_id' => $organization->id,
            ]
        );

        $this->session->put(
            config('active-role.session_key'),
            [
                'user_id' => $this->user->id,
                'role' => $role,
            ]
        );
    }

    public function test_organization_role_grants_permission(): void
    {
        $this->assign($this->main, 'owner');

        $this->select($this->main, 'owner');

        $this->assertTrue(
            $this->authorization->allows(
                $this->user,
                $this->session,
                'staff.create-admin'
            )
        );
    }

    public function test_legacy_role_does_not_grant_access(): void
    {
        $this->user->assignRole('developer');

        $this->select($this->main, 'developer');

        $this->assertEmpty(
            $this->authorization->permissions(
                $this->user,
                $this->session
            )
        );
    }

    public function test_owner_permission_does_not_cross_organizations(): void
    {
        $this->assign($this->main, 'owner');
        $this->assign($this->other, 'coach');

        $this->select($this->other, 'coach');

        $this->assertFalse(
            $this->authorization->allows(
                $this->user,
                $this->session,
                'staff.create-admin'
            )
        );

        $this->assertTrue(
            $this->authorization->allows(
                $this->user,
                $this->session,
                'attendance.view'
            )
        );
    }

    public function test_forged_owner_role_is_denied(): void
    {
        $this->assign($this->main, 'owner');
        $this->assign($this->other, 'coach');

        $this->select($this->other, 'owner');

        $this->assertNull(
            $this->authorization->role(
                $this->user,
                $this->session
            )
        );

        $this->assertEmpty(
            $this->authorization->permissions(
                $this->user,
                $this->session
            )
        );
    }

    public function test_unrelated_organization_is_denied(): void
    {
        $this->assign($this->main, 'owner');

        $this->select($this->other, 'owner');

        $this->assertEmpty(
            $this->authorization->permissions(
                $this->user,
                $this->session
            )
        );
    }

    public function test_revoked_role_loses_access_immediately(): void
    {
        $assignment = $this->assign(
            $this->main,
            'owner'
        );

        $this->select($this->main, 'owner');

        $assignment->delete();

        $this->assertEmpty(
            $this->authorization->permissions(
                $this->user,
                $this->session
            )
        );
    }

    public function test_default_role_uses_lowest_privilege(): void
    {
        $this->assign($this->main, 'owner');
        $this->assign($this->main, 'coach');

        $this->assertSame(
            'coach',
            $this->authorization->role(
                $this->user,
                $this->session
            )
        );
    }

    public function test_multiple_organizations_require_selection(): void
    {
        $this->assign($this->main, 'owner');
        $this->assign($this->other, 'coach');

        $this->assertNull(
            $this->authorization->role(
                $this->user,
                $this->session
            )
        );
    }

    public function test_inactive_membership_loses_access(): void
    {
        $assignment = $this->assign(
            $this->main,
            'owner'
        );

        $this->select($this->main, 'owner');

        $assignment->membership
            ->forceFill(['is_active' => false])
            ->saveOrFail();

        $this->assertEmpty(
            $this->authorization->permissions(
                $this->user,
                $this->session
            )
        );
    }

    public function test_password_change_required_denies_access(): void
    {
        $this->assign($this->main, 'owner');

        $this->select($this->main, 'owner');

        $this->user->forceFill([
            'must_change_password' => true,
        ])->saveOrFail();

        $this->assertEmpty(
            $this->authorization->permissions(
                $this->user,
                $this->session
            )
        );
    }
}
