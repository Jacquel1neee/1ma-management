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
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationContextTest extends TestCase
{
    use RefreshDatabase;

    private Organization $main;

    private Organization $other;

    private OrganizationContext $context;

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
            'slug' => 'test-organization-b',
            'student_code_prefix' => 'TEST',
            'is_active' => true,
        ])->saveOrFail();

        $this->context = app(OrganizationContext::class);
    }

    private function assign(
        User $user,
        Organization $organization,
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

    private function sessionStore(): Store
    {
        $session = new Store(
            'organization-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        return $session;
    }

    public function test_single_organization_resolves_membership(): void
    {
        $user = User::factory()->create();

        $assignment = $this->assign(
            $user,
            $this->main,
            'coach'
        );

        $resolved = $this->context->resolve(
            $user,
            $this->sessionStore()
        );

        $this->assertInstanceOf(
            OrganizationMembership::class,
            $resolved
        );

        $this->assertSame(
            $assignment->membership_id,
            $resolved->id
        );
    }

    public function test_unrelated_organization_is_denied(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'owner');

        $this->assertNull(
            $this->context->membership(
                $user,
                $this->other->id
            )
        );

        $this->assertEmpty(
            $this->context->permissionsFor(
                $user,
                $this->other->id,
                'owner'
            )
        );
    }

    public function test_roles_are_organization_specific(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'owner');
        $this->assign($user, $this->other, 'coach');

        $this->assertContains(
            'staff.create-admin',
            $this->context->permissionsFor(
                $user,
                $this->main->id,
                'owner'
            )
        );

        $this->assertNotContains(
            'staff.create-admin',
            $this->context->permissionsFor(
                $user,
                $this->other->id,
                'coach'
            )
        );

        $this->assertEmpty(
            $this->context->permissionsFor(
                $user,
                $this->other->id,
                'owner'
            )
        );
    }

    public function test_custom_permissions_do_not_cross_organizations(): void
    {
        $user = User::factory()->create();

        $assignment = $this->assign(
            $user,
            $this->main,
            'coach'
        );

        $this->assign($user, $this->other, 'coach');

        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $assignment->id,
            'permission_id' => Permission::findByName(
                'payroll.view-all',
                'web'
            )->id,
        ])->saveOrFail();

        $this->assertContains(
            'payroll.view-all',
            $this->context->permissionsFor(
                $user,
                $this->main->id,
                'coach'
            )
        );

        $this->assertNotContains(
            'payroll.view-all',
            $this->context->permissionsFor(
                $user,
                $this->other->id,
                'coach'
            )
        );
    }

    public function test_multiple_organizations_require_selection(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'owner');
        $this->assign($user, $this->other, 'coach');

        $this->assertNull(
            $this->context->resolve(
                $user,
                $this->sessionStore()
            )
        );
    }

    public function test_valid_selected_organization_is_resolved(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'owner');
        $this->assign($user, $this->other, 'coach');

        $session = $this->sessionStore();

        $session->put(OrganizationContext::SESSION_KEY, [
            'user_id' => $user->id,
            'organization_id' => $this->other->id,
        ]);

        $this->assertSame(
            $this->other->id,
            $this->context->resolve(
                $user,
                $session
            )?->organization_id
        );
    }

    public function test_forged_organization_context_is_denied(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'coach');

        $session = $this->sessionStore();

        $session->put(OrganizationContext::SESSION_KEY, [
            'user_id' => $user->id,
            'organization_id' => $this->other->id,
        ]);

        $this->assertNull(
            $this->context->resolve($user, $session)
        );
    }

    public function test_another_users_context_is_denied(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $this->assign($user, $this->main, 'coach');

        $session = $this->sessionStore();

        $session->put(OrganizationContext::SESSION_KEY, [
            'user_id' => $otherUser->id,
            'organization_id' => $this->main->id,
        ]);

        $this->assertNull(
            $this->context->resolve($user, $session)
        );
    }

    public function test_inactive_membership_is_denied(): void
    {
        $user = User::factory()->create();

        $assignment = $this->assign(
            $user,
            $this->main,
            'owner'
        );

        $assignment->membership
            ->forceFill(['is_active' => false])
            ->saveOrFail();

        $this->assertEmpty(
            $this->context->availableOrganizations($user)
        );
    }

    public function test_inactive_organization_is_denied(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'owner');

        $this->main->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->assertEmpty(
            $this->context->availableOrganizations($user)
        );
    }

    public function test_inactive_account_is_denied(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'owner');

        $user->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->assertEmpty(
            $this->context->availableOrganizations($user)
        );
    }

    public function test_removed_role_loses_organization_access(): void
    {
        $user = User::factory()->create();

        $assignment = $this->assign(
            $user,
            $this->main,
            'coach'
        );

        $assignment->delete();

        $this->assertEmpty(
            $this->context->availableOrganizations($user)
        );
    }

    public function test_organization_endpoint_resolves_context(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'coach');

        $this->actingAs($user)
            ->getJson(route('organizations.index'))
            ->assertOk()
            ->assertJsonPath('switching_enabled', false)
            ->assertJsonPath(
                'active_organization_id',
                $this->main->id
            )
            ->assertJsonCount(1, 'organizations');
    }

    public function test_switching_remains_safety_locked(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->main, 'owner');
        $this->assign($user, $this->other, 'coach');

        $this->actingAs($user)
            ->post(route('organizations.switch'), [
                'organization_id' => $this->other->id,
            ])
            ->assertForbidden();
    }
}
