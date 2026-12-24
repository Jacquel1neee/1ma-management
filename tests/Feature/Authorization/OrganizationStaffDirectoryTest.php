<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRolePermission;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\OrganizationStaffDirectory;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $a;

    private Organization $b;

    private OrganizationStaffDirectory $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->a = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->b = new Organization;

        $this->b->forceFill([
            'name' => 'External Academy',
            'slug' => 'external-academy',
            'student_code_prefix' => 'EXT',
            'is_active' => true,
        ])->saveOrFail();

        $this->directory = app(
            OrganizationStaffDirectory::class
        );
    }

    private function assign(
        Organization $organization,
        User $user,
        string $role,
        bool $active = true
    ): OrganizationUserRole {
        $membership = new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'is_active' => $active,
        ])->saveOrFail();

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $assignment;
    }

    public function test_directory_only_contains_local_staff(): void
    {
        $local = User::factory()->create();
        $external = User::factory()->create();

        $this->assign($this->a, $local, 'coach');
        $this->assign($this->b, $external, 'owner');

        $data = $this->directory->build($this->a->id);

        $this->assertSame(
            [$local->id],
            $data['staff']->getCollection()->pluck('id')->all()
        );

        $this->assertSame(1, $data['statistics']['total']);
    }

    public function test_search_cannot_find_external_staff(): void
    {
        $external = User::factory()->create([
            'name' => 'External Secret Staff',
        ]);

        $this->assign($this->b, $external, 'coach');

        $data = $this->directory->build(
            $this->a->id,
            'External Secret'
        );

        $this->assertSame(0, $data['staff']->total());
    }

    public function test_role_filter_uses_local_roles(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach');
        $this->assign($this->b, $user, 'owner');

        $data = $this->directory->build(
            $this->a->id,
            '',
            'owner'
        );

        $this->assertSame(0, $data['staff']->total());
    }

    public function test_external_owner_role_is_not_displayed(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach');
        $this->assign($this->b, $user, 'owner');

        $data = $this->directory->build($this->a->id);

        $row = $data['staff']->getCollection()->first();

        $this->assertSame(
            ['coach'],
            $row->roles->pluck('name')->all()
        );

        $this->assertFalse($row->is_protected);
    }

    public function test_local_owner_is_protected(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'owner');

        $data = $this->directory->build($this->a->id);

        $this->assertTrue(
            $data['staff']->getCollection()->first()->is_protected
        );
    }

    public function test_membership_status_is_organization_specific(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach', false);
        $this->assign($this->b, $user, 'coach', true);

        $data = $this->directory->build(
            $this->a->id,
            '',
            '',
            'inactive'
        );

        $this->assertSame(1, $data['staff']->total());
        $this->assertSame(0, $data['statistics']['active']);
        $this->assertSame(1, $data['statistics']['inactive']);
    }

    public function test_inactive_global_account_is_not_active(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
        ]);

        $this->assign($this->a, $user, 'coach');

        $data = $this->directory->build(
            $this->a->id,
            '',
            '',
            'active'
        );

        $this->assertSame(0, $data['staff']->total());
        $this->assertSame(1, $data['statistics']['inactive']);
    }

    public function test_external_custom_grants_are_not_counted(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach');

        $external = $this->assign(
            $this->b,
            $user,
            'coach'
        );

        $grant = new OrganizationRolePermission;

        $grant->forceFill([
            'organization_user_role_id' => $external->id,
            'permission_id' => Permission::findByName(
                'payroll.view-all',
                'web'
            )->id,
        ])->saveOrFail();

        $data = $this->directory->build($this->a->id);

        $this->assertSame(
            0,
            $data['statistics']['custom_access']
        );

        $data = $this->directory->build($this->b->id);

        $this->assertSame(
            1,
            $data['statistics']['custom_access']
        );
    }

    public function test_global_login_activity_is_not_exposed(): void
    {
        $user = User::factory()->create([
            'last_login_at' => now(),
        ]);

        $this->assign($this->a, $user, 'coach');

        $data = $this->directory->build($this->a->id);

        $this->assertNull(
            $data['staff']->getCollection()->first()->last_login_at
        );
    }

    public function test_directory_does_not_expose_password_fields(): void
    {
        $user = User::factory()->create();

        $this->assign($this->a, $user, 'coach');

        $data = $this->directory->build($this->a->id);

        $row = $data['staff']->getCollection()->first();

        $this->assertFalse(property_exists($row, 'password'));

        $this->assertFalse(
            property_exists($row, 'remember_token')
        );
    }
}
