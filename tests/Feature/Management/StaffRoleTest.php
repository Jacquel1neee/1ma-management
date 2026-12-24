<?php

namespace Tests\Feature\Management;

use App\Models\User;
use App\Models\UserRolePermission;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffRoleTest extends TestCase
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

    private function endpoint(User $user): string
    {
        return "/admin/staff/{$user->id}/roles";
    }

    public function test_admin_can_assign_second_role(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patch($this->endpoint($coach), [
                'role' => 'admin',
                'operation' => 'assign',
            ])->assertRedirect();

        $this->assertTrue(
            $coach->fresh()->hasAllRoles(['admin', 'coach'])
        );

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'role_changed',
            'actor_id' => $admin->id,
            'subject_id' => $coach->id,
        ]);
    }

    public function test_role_can_be_removed(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');
        $coach->assignRole('admin');

        $this->actingAs($admin)
            ->patch($this->endpoint($coach), [
                'role' => 'admin',
                'operation' => 'remove',
            ])->assertRedirect();

        $this->assertFalse(
            $coach->fresh()->hasRole('admin')
        );

        $this->assertTrue(
            $coach->fresh()->hasRole('coach')
        );
    }

    public function test_last_staff_role_cannot_be_removed(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patchJson($this->endpoint($coach), [
                'role' => 'coach',
                'operation' => 'remove',
            ])->assertUnprocessable();

        $this->assertTrue(
            $coach->fresh()->hasRole('coach')
        );
    }

    public function test_coach_cannot_assign_roles(): void
    {
        $actor = $this->account('coach');
        $target = $this->account('coach');

        $this->actingAs($actor)
            ->patchJson($this->endpoint($target), [
                'role' => 'admin',
                'operation' => 'assign',
            ])->assertForbidden();
    }

    public function test_admin_cannot_modify_own_roles(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->patchJson($this->endpoint($admin), [
                'role' => 'coach',
                'operation' => 'assign',
            ])->assertForbidden();
    }

    public function test_developer_role_is_protected(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patchJson($this->endpoint($coach), [
                'role' => 'developer',
                'operation' => 'assign',
            ])->assertUnprocessable();

        $this->assertFalse(
            $coach->fresh()->hasRole('developer')
        );
    }

    public function test_owner_role_is_protected(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patchJson($this->endpoint($coach), [
                'role' => 'owner',
                'operation' => 'assign',
            ])->assertUnprocessable();
    }

    public function test_admin_cannot_modify_developer_account(): void
    {
        $admin = $this->account('admin');
        $developer = $this->account('developer');

        $this->actingAs($admin)
            ->patchJson($this->endpoint($developer), [
                'role' => 'coach',
                'operation' => 'assign',
            ])->assertForbidden();
    }

    public function test_coach_context_cannot_borrow_admin_role(): void
    {
        $actor = $this->account('coach');
        $actor->assignRole('admin');

        $target = $this->account('coach');

        $this->actingAs($actor)
            ->patchJson($this->endpoint($target), [
                'role' => 'admin',
                'operation' => 'assign',
            ])->assertForbidden();
    }

    public function test_role_removal_clears_custom_permissions(): void
    {
        $admin = $this->account('admin');
        $target = $this->account('coach');
        $target->assignRole('admin');

        $record = new UserRolePermission;

        $record->forceFill([
            'user_id' => $target->id,
            'role_id' => Role::findByName('coach', 'web')->id,
            'permission_id' => Permission::findByName(
                'payments.approve',
                'web'
            )->id,
        ])->saveOrFail();

        $this->actingAs($admin)
            ->patch($this->endpoint($target), [
                'role' => 'coach',
                'operation' => 'remove',
            ])->assertRedirect();

        $this->assertDatabaseCount(
            'user_role_permissions',
            0
        );

        $this->patch($this->endpoint($target), [
            'role' => 'coach',
            'operation' => 'assign',
        ])->assertRedirect();

        $this->assertDatabaseCount(
            'user_role_permissions',
            0
        );
    }

    public function test_role_change_revokes_existing_sessions(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        DB::table('sessions')->insert([
            'id' => 'staff-role-test-session',
            'user_id' => $coach->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($admin)
            ->patch($this->endpoint($coach), [
                'role' => 'admin',
                'operation' => 'assign',
            ])->assertRedirect();

        $this->assertDatabaseMissing('sessions', [
            'id' => 'staff-role-test-session',
        ]);
    }

    public function test_duplicate_assignment_does_not_create_audit(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patch($this->endpoint($coach), [
                'role' => 'coach',
                'operation' => 'assign',
            ])->assertRedirect();

        $this->assertDatabaseCount('audit_logs', 0);
    }
}
