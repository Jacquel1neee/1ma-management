<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeveloperTenantRoleIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function assignTenantRole(
        OrganizationMembership $membership,
        string $name
    ): void {
        $role = Role::findOrCreate($name, 'web');

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => $role->id,
        ])->saveOrFail();
    }

    private function membershipFor(User $user): OrganizationMembership
    {
        $organization = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $membership = new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->saveOrFail();

        return $membership;
    }

    public function test_developer_only_membership_does_not_grant_academy_access(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $membership = $this->membershipFor($user);

        $this->assignTenantRole($membership, 'developer');

        $context = app(OrganizationContext::class);

        $this->assertTrue(
            $context->availableOrganizations($user)->isEmpty()
        );

        $this->assertNull(
            $context->membership(
                $user,
                $membership->organization_id
            )
        );

        $this->assertTrue(
            $context->availableRoles(
                $user,
                $membership->organization_id
            )->isEmpty()
        );

        $this->assertTrue(
            $context->permissionsFor(
                $user,
                $membership->organization_id,
                'developer'
            )->isEmpty()
        );
    }

    public function test_developer_identity_does_not_remove_separately_assigned_academy_role(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole(
            Role::findOrCreate('developer', 'web')
        );

        $membership = $this->membershipFor($user);

        $this->assignTenantRole($membership, 'developer');
        $this->assignTenantRole($membership, 'coach');

        $context = app(OrganizationContext::class);

        $this->assertTrue(
            $context->availableOrganizations($user)
                ->contains('id', $membership->organization_id)
        );

        $this->assertSame(
            ['coach'],
            $context->availableRoles(
                $user,
                $membership->organization_id
            )->all()
        );

        $this->assertTrue(
            $context->permissionsFor(
                $user,
                $membership->organization_id,
                'developer'
            )->isEmpty()
        );
    }
}
