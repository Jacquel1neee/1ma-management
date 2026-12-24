<?php

namespace Tests\Feature\Management;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaffManagementTest extends TestCase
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

    public function test_admin_can_open_staff_details(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->get("/admin/staff/{$coach->id}/edit")
            ->assertOk()
            ->assertSee($coach->email);
    }

    public function test_admin_can_update_coach_name(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patch("/admin/staff/{$coach->id}", [
                'name' => 'Updated Coach',
            ])
            ->assertRedirect();

        $this->assertSame(
            'Updated Coach',
            $coach->fresh()->name
        );

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'updated',
            'subject_id' => $coach->id,
        ]);
    }

    public function test_untrusted_fields_are_ignored(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patch("/admin/staff/{$coach->id}", [
                'name' => 'Updated Coach',
                'email' => 'injected@example.test',
                'role' => 'developer',
                'is_active' => false,
            ])
            ->assertRedirect();

        $fresh = $coach->fresh();

        $this->assertSame($coach->email, $fresh->email);
        $this->assertTrue($fresh->is_active);
        $this->assertFalse($fresh->hasRole('developer'));
    }

    public function test_admin_cannot_update_developer(): void
    {
        $admin = $this->account('admin');
        $developer = $this->account('developer');

        $this->actingAs($admin)
            ->patchJson("/admin/staff/{$developer->id}", [
                'name' => 'Unauthorized',
            ])
            ->assertForbidden();
    }

    public function test_staff_cannot_modify_own_account(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->patchJson("/admin/staff/{$admin->id}", [
                'name' => 'Unauthorized',
            ])
            ->assertForbidden();
    }

    public function test_default_coach_cannot_update_staff(): void
    {
        $actor = $this->account('coach');
        $target = $this->account('coach');

        $this->actingAs($actor)
            ->patchJson("/admin/staff/{$target->id}", [
                'name' => 'Unauthorized',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_deactivate_coach(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        DB::table('sessions')->insert([
            'id' => 'coach-test-session',
            'user_id' => $coach->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($admin)
            ->patch("/admin/staff/{$coach->id}/status", [
                'active' => '0',
                'reason' => 'Test deactivation',
            ])
            ->assertRedirect();

        $fresh = $coach->fresh();

        $this->assertFalse($fresh->is_active);
        $this->assertEquals($admin->id, $fresh->deactivated_by);
        $this->assertNotNull($fresh->deactivated_at);

        $this->assertDatabaseMissing('sessions', [
            'id' => 'coach-test-session',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'deactivated',
            'subject_id' => $coach->id,
        ]);
    }

    public function test_admin_can_reactivate_coach(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $coach->forceFill([
            'is_active' => false,
            'deactivated_at' => now(),
            'deactivated_by' => $admin->id,
        ])->save();

        $this->actingAs($admin)
            ->patch("/admin/staff/{$coach->id}/status", [
                'active' => '1',
            ])
            ->assertRedirect();

        $fresh = $coach->fresh();

        $this->assertTrue($fresh->is_active);
        $this->assertNull($fresh->deactivated_at);
        $this->assertNull($fresh->deactivated_by);
    }

    public function test_deactivation_requires_reason(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patchJson("/admin/staff/{$coach->id}/status", [
                'active' => '0',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertTrue($coach->fresh()->is_active);
    }

    public function test_last_owner_is_protected(): void
    {
        $developer = $this->account('developer');
        $owner = $this->account('owner');

        $this->actingAs($developer)
            ->patchJson("/admin/staff/{$owner->id}/status", [
                'active' => '0',
                'reason' => 'Test',
            ])
            ->assertForbidden();

        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_member_cannot_be_edited_as_staff(): void
    {
        $admin = $this->account('admin');
        $parent = $this->account('parent');

        $this->actingAs($admin)
            ->patchJson("/admin/staff/{$parent->id}", [
                'name' => 'Unauthorized',
            ])
            ->assertForbidden();
    }

    public function test_repeated_status_does_not_duplicate_audit(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->patch("/admin/staff/{$coach->id}/status", [
                'active' => '1',
            ])
            ->assertRedirect();

        $this->assertSame(0, AuditLog::query()->count());
    }
}
