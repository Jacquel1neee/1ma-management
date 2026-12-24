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
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $a;

    private Organization $b;

    private OrganizationStaffService $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->a = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->b = new Organization;

        $this->b->forceFill([
            'name' => 'Test Academy B',
            'slug' => 'test-academy-b',
            'student_code_prefix' => 'TEST',
            'is_active' => true,
        ])->saveOrFail();

        $this->staff = app(OrganizationStaffService::class);
    }

    private function assign(
        Organization $organization,
        User $user,
        string $role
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

    public function test_directory_excludes_other_organizations(): void
    {
        $local = User::factory()->create();
        $external = User::factory()->create();

        $this->assign($this->a, $local, 'coach');
        $this->assign($this->b, $external, 'owner');

        $this->assertSame(
            [$local->id],
            $this->staff->query($this->a->id)
                ->pluck('user_id')->all()
        );
    }

    public function test_legacy_staff_without_membership_is_excluded(): void
    {
        $user = User::factory()->create();

        $user->assignRole('developer');

        $this->assertNull(
            $this->staff->membership($this->a->id, $user)
        );
    }

    public function test_member_only_account_is_excluded(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'parent');

        $this->assertNull(
            $this->staff->membership($this->a->id, $user)
        );
    }

    public function test_rank_is_organization_specific(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach');
        $this->assign($this->b, $user, 'owner');

        $this->assertSame(
            100,
            $this->staff->rank($this->a->id, $user)
        );

        $this->assertSame(
            300,
            $this->staff->rank($this->b->id, $user)
        );
    }

    public function test_roles_do_not_cross_organizations(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach');
        $this->assign($this->b, $user, 'developer');

        $this->assertSame(
            ['coach'],
            $this->staff->roles($this->a->id, $user)
                ->pluck('name')->all()
        );

        $this->assertNull(
            $this->staff->assignment(
                $this->a->id,
                $user,
                'developer'
            )
        );
    }

    public function test_custom_permissions_are_isolated(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach');

        $assignment = $this->assign(
            $this->b,
            $user,
            'coach'
        );

        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $assignment->id,
            'permission_id' => Permission::findByName(
                'payroll.view-all',
                'web'
            )->id,
        ])->saveOrFail();

        $this->assertFalse(
            $this->staff->assignedPermissions($this->a->id, $user)
                ->contains('payroll.view-all')
        );

        $this->assertTrue(
            $this->staff->assignedPermissions($this->b->id, $user)
                ->contains('payroll.view-all')
        );
    }

    public function test_last_owner_is_protected_per_organization(): void
    {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->assign($this->a, $ownerA, 'owner');
        $this->assign($this->b, $ownerB, 'owner');

        $this->assertTrue(
            $this->staff->isLastActiveOwner($this->a->id, $ownerA)
        );
    }

    public function test_second_active_local_owner_removes_last_owner_status(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->assign($this->a, $first, 'owner');
        $this->assign($this->a, $second, 'owner');

        $this->assertFalse(
            $this->staff->isLastActiveOwner($this->a->id, $first)
        );
    }

    public function test_inactive_membership_does_not_count_as_active_owner(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->assign($this->a, $first, 'owner');

        $assignment = $this->assign(
            $this->a,
            $second,
            'owner'
        );

        $assignment->membership
            ->forceFill(['is_active' => false])
            ->saveOrFail();

        $this->assertTrue(
            $this->staff->isLastActiveOwner($this->a->id, $first)
        );
    }

    public function test_inactive_account_does_not_count_as_active_owner(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->assign($this->a, $first, 'owner');
        $this->assign($this->a, $second, 'owner');

        $second->forceFill(['is_active' => false])
            ->saveOrFail();

        $this->assertTrue(
            $this->staff->isLastActiveOwner($this->a->id, $first)
        );
    }

    public function test_inactive_staff_remains_visible_for_management(): void
    {
        $user = User::factory()->create();

        $assignment = $this->assign(
            $this->a,
            $user,
            'coach'
        );

        $assignment->membership
            ->forceFill(['is_active' => false])
            ->saveOrFail();

        $membership = $this->staff->membership(
            $this->a->id,
            $user
        );

        $this->assertNotNull($membership);
        $this->assertFalse($membership->is_active);
    }

    public function test_inactive_organization_is_excluded(): void
    {
        $user = User::factory()->create();

        $this->assign($this->b, $user, 'coach');

        $this->b->forceFill(['is_active' => false])
            ->saveOrFail();

        $this->assertNull(
            $this->staff->membership($this->b->id, $user)
        );
    }
}
