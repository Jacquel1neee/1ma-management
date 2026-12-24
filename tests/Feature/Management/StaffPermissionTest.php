<?php

namespace Tests\Feature\Management;

use App\Models\User;
use App\Models\UserRolePermission;
use App\Services\ActiveRoleContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'role' => 'coach',
            'permission' => 'payments.approve',
            'operation' => 'grant',
        ], $overrides);
    }

    private function grant(User $user, string $permission): void
    {
        $record = new UserRolePermission;

        $record->forceFill([
            'user_id' => $user->id,
            'role_id' => Role::findByName('coach', 'web')->id,
            'permission_id' => Permission::findByName(
                $permission,
                'web'
            )->id,
        ])->saveOrFail();
    }

    public function test_admin_can_open_permission_editor(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->get("/admin/staff/{$coach->id}/permissions")
            ->assertOk()
            ->assertSee('Permission management');
    }

    public function test_staff_directory_links_to_details(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk()
            ->assertSee(
                route('admin.staff.edit', $coach),
                false
            );
    }

    public function test_admin_can_grant_role_permission(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patch(
                "/admin/staff/{$coach->id}/permissions",
                $this->payload()
            )->assertRedirect();

        $this->assertDatabaseHas('user_role_permissions', [
            'user_id' => $coach->id,
            'role_id' => Role::findByName('coach', 'web')->id,
            'permission_id' => Permission::findByName(
                'payments.approve',
                'web'
            )->id,
            'granted_by' => $admin->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'permissions',
            'action' => 'granted',
            'subject_id' => $coach->id,
        ]);
    }

    public function test_admin_can_revoke_custom_permission(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->grant($coach, 'payments.approve');

        $this->actingAs($admin)
            ->patch(
                "/admin/staff/{$coach->id}/permissions",
                $this->payload([
                    'operation' => 'revoke',
                ])
            )->assertRedirect();

        $this->assertDatabaseCount(
            'user_role_permissions',
            0
        );

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'permissions',
            'action' => 'revoked',
        ]);
    }

    public function test_default_coach_cannot_grant_permissions(): void
    {
        $actor = $this->account('coach');
        $target = $this->account('coach');

        $this->actingAs($actor)
            ->patchJson(
                "/admin/staff/{$target->id}/permissions",
                $this->payload()
            )->assertForbidden();

        $this->assertDatabaseCount(
            'user_role_permissions',
            0
        );
    }

    public function test_admin_cannot_modify_developer_permissions(): void
    {
        $admin = $this->account('admin');
        $developer = $this->account('developer');

        $developer->assignRole('coach');

        $this->actingAs($admin)
            ->patchJson(
                "/admin/staff/{$developer->id}/permissions",
                $this->payload()
            )->assertForbidden();
    }

    public function test_staff_cannot_grant_own_permissions(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->patchJson(
                "/admin/staff/{$admin->id}/permissions",
                $this->payload([
                    'role' => 'admin',
                ])
            )->assertForbidden();
    }

    public function test_unassigned_role_is_rejected(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patchJson(
                "/admin/staff/{$coach->id}/permissions",
                $this->payload([
                    'role' => 'admin',
                ])
            )->assertForbidden();
    }

    public function test_unknown_permission_is_rejected(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patchJson(
                "/admin/staff/{$coach->id}/permissions",
                $this->payload([
                    'permission' => 'unknown.permission',
                ])
            )->assertUnprocessable();
    }

    public function test_default_permission_cannot_be_revoked(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patchJson(
                "/admin/staff/{$coach->id}/permissions",
                $this->payload([
                    'permission' => 'attendance.view',
                    'operation' => 'revoke',
                ])
            )->assertForbidden();

        $this->assertTrue(
            Role::findByName('coach', 'web')
                ->hasPermissionTo('attendance.view')
        );
    }

    public function test_duplicate_grant_is_not_created(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin);

        for ($i = 0; $i < 2; $i++) {
            $this->patch(
                "/admin/staff/{$coach->id}/permissions",
                $this->payload()
            )->assertRedirect();
        }

        $this->assertDatabaseCount(
            'user_role_permissions',
            1
        );

        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_custom_permission_is_role_specific(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $coach->assignRole('parent');

        $this->actingAs($admin)
            ->patch(
                "/admin/staff/{$coach->id}/permissions",
                $this->payload()
            )->assertRedirect();

        $context = app(
            ActiveRoleContext::class
        );

        $this->assertTrue(
            $context->permissionsFor($coach, 'coach')
                ->contains('payments.approve')
        );

        $this->assertFalse(
            $context->permissionsFor($coach, 'parent')
                ->contains('payments.approve')
        );
    }
}
