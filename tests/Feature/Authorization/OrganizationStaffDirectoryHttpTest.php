<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffDirectoryHttpTest extends TestCase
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
            'name' => 'External Academy',
            'slug' => 'external-academy',
            'student_code_prefix' => 'EXT',
            'is_active' => true,
        ])->saveOrFail();
    }

    private function assign(
        Organization $organization,
        User $user,
        string $role
    ): void {
        $membership = new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->saveOrFail();

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();

        $this->assign($this->a, $admin, 'admin');

        return $admin;
    }

    public function test_directory_excludes_external_staff(): void
    {
        $admin = $this->admin();

        $local = User::factory()->create([
            'name' => 'Local Coach Alpha',
        ]);

        $external = User::factory()->create([
            'name' => 'External Secret Staff',
        ]);

        $this->assign($this->a, $local, 'coach');
        $this->assign($this->b, $external, 'owner');

        $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk()
            ->assertViewIs('management.staff.organization-index')
            ->assertSee('Local Coach Alpha')
            ->assertDontSee('External Secret Staff')
            ->assertViewHas('statistics', [
                'total' => 2,
                'active' => 2,
                'inactive' => 0,
                'custom_access' => 0,
            ]);
    }

    public function test_external_staff_cannot_be_found_by_search(): void
    {
        $admin = $this->admin();

        $external = User::factory()->create([
            'name' => 'External Secret Staff',
        ]);

        $this->assign($this->b, $external, 'coach');

        $this->actingAs($admin)
            ->get('/admin/staff?search=External+Secret')
            ->assertOk()
            ->assertDontSee('External Secret Staff')
            ->assertSee('No matching staff accounts');
    }

    public function test_legacy_only_staff_is_not_listed(): void
    {
        $admin = $this->admin();

        $legacy = User::factory()->create([
            'name' => 'Legacy Only Account',
        ]);

        $legacy->assignRole('coach');

        $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk()
            ->assertDontSee('Legacy Only Account');
    }

    public function test_role_filter_cannot_use_external_roles(): void
    {
        $admin = $this->admin();

        $coach = User::factory()->create([
            'name' => 'Shared Staff Account',
        ]);

        $this->assign($this->a, $coach, 'coach');
        $this->assign($this->b, $coach, 'owner');

        $this->actingAs($admin)
            ->get('/admin/staff?role=owner')
            ->assertOk()
            ->assertDontSee('Shared Staff Account');
    }

    public function test_default_coach_cannot_view_directory(): void
    {
        $coach = User::factory()->create();

        $this->assign($this->a, $coach, 'coach');

        $this->actingAs($coach)
            ->get('/admin/staff')
            ->assertForbidden();
    }

    public function test_external_staff_details_are_blocked(): void
    {
        $admin = $this->admin();

        $external = User::factory()->create();

        $external->assignRole('coach');

        $this->assign($this->b, $external, 'coach');

        $this->actingAs($admin)
            ->get(route('admin.staff.edit', $external))
            ->assertForbidden();
    }

    public function test_staff_creation_is_locked_during_cutover(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson('/admin/staff', [
                'name' => 'Blocked Coach',
                'email' => 'blocked@example.test',
                'role' => 'coach',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', [
            'email' => 'blocked@example.test',
        ]);
    }

    public function test_staff_update_is_locked_during_cutover(): void
    {
        $admin = $this->admin();

        $coach = User::factory()->create([
            'name' => 'Original Coach',
        ]);

        $coach->assignRole('coach');

        $this->assign($this->a, $coach, 'coach');

        $this->actingAs($admin)
            ->patchJson(route('admin.staff.update', $coach), [
                'name' => 'Changed Coach',
            ])
            ->assertForbidden();

        $this->assertSame(
            'Original Coach',
            $coach->fresh()->name
        );
    }

    public function test_directory_is_not_cacheable(): void
    {
        $response = $this->actingAs($this->admin())
            ->get('/admin/staff')
            ->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->assertStringContainsString(
            'private',
            $response->headers->get('Cache-Control')
        );
    }
}
