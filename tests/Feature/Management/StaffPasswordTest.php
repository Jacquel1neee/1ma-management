<?php

namespace Tests\Feature\Management;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(string $role): User
    {
        $user = User::factory()->create([
            'password' => Hash::make('TestingPassword123!'),
        ]);

        $user->assignRole($role);

        return $user;
    }

    private function endpoint(User $user): string
    {
        return "/admin/staff/{$user->id}/reset-password";
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'password' => 'TestingPassword123!',
            'confirm_reset' => '1',
        ], $overrides);
    }

    public function test_admin_can_reset_coach_password(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $response = $this->actingAs($admin)
            ->post(
                $this->endpoint($coach),
                $this->payload()
            )->assertOk();

        $temporary = $response->viewData('temporaryPassword');

        $fresh = $coach->fresh();

        $this->assertTrue(
            Hash::check($temporary, $fresh->password)
        );

        $this->assertTrue($fresh->must_change_password);

        $this->assertFalse(
            Hash::check('TestingPassword123!', $fresh->password)
        );

        $this->assertNotSame(
            $temporary,
            $fresh->password
        );
    }

    public function test_wrong_actor_password_is_rejected(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->postJson(
                $this->endpoint($coach),
                $this->payload([
                    'password' => 'WrongPassword123!',
                ])
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertSame(
            $coach->password,
            $coach->fresh()->password
        );
    }

    public function test_confirmation_is_required(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $this->actingAs($admin)
            ->postJson(
                $this->endpoint($coach),
                ['password' => 'TestingPassword123!']
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirm_reset');
    }

    public function test_coach_cannot_reset_staff_password(): void
    {
        $actor = $this->account('coach');
        $target = $this->account('coach');

        $this->actingAs($actor)
            ->postJson(
                $this->endpoint($target),
                $this->payload()
            )->assertForbidden();
    }

    public function test_admin_cannot_reset_developer_password(): void
    {
        $admin = $this->account('admin');
        $developer = $this->account('developer');

        $this->actingAs($admin)
            ->postJson(
                $this->endpoint($developer),
                $this->payload()
            )->assertForbidden();
    }

    public function test_admin_cannot_reset_own_password(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->postJson(
                $this->endpoint($admin),
                $this->payload()
            )->assertForbidden();
    }

    public function test_admin_cannot_reset_owner_password(): void
    {
        $admin = $this->account('admin');
        $owner = $this->account('owner');

        $this->actingAs($admin)
            ->postJson(
                $this->endpoint($owner),
                $this->payload()
            )->assertForbidden();
    }

    public function test_inactive_target_is_rejected(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $coach->forceFill([
            'is_active' => false,
        ])->save();

        $this->actingAs($admin)
            ->postJson(
                $this->endpoint($coach),
                $this->payload()
            )->assertForbidden();
    }

    public function test_coach_context_cannot_borrow_admin_access(): void
    {
        $actor = $this->account('coach');
        $actor->assignRole('admin');

        $target = $this->account('coach');

        $this->actingAs($actor)
            ->postJson(
                $this->endpoint($target),
                $this->payload()
            )->assertForbidden();
    }

    public function test_reset_revokes_sessions_and_remember_token(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $coach->forceFill([
            'remember_token' => 'old-test-token',
        ])->save();

        DB::table('sessions')->insert([
            'id' => 'reset-test-session',
            'user_id' => $coach->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($admin)
            ->post(
                $this->endpoint($coach),
                $this->payload()
            )->assertOk();

        $this->assertDatabaseMissing('sessions', [
            'id' => 'reset-test-session',
        ]);

        $this->assertNotSame(
            'old-test-token',
            $coach->fresh()->remember_token
        );
    }

    public function test_password_is_not_stored_in_audit_or_session(): void
    {
        $admin = $this->account('admin');
        $coach = $this->account('coach');

        $response = $this->actingAs($admin)
            ->post(
                $this->endpoint($coach),
                $this->payload()
            )->assertOk();

        $temporary = $response->viewData('temporaryPassword');

        $audit = AuditLog::query()
            ->where('action', 'password_reset')
            ->firstOrFail();

        $this->assertStringNotContainsString(
            $temporary,
            $audit->toJson()
        );

        $this->assertStringNotContainsString(
            'TestingPassword123!',
            $audit->toJson()
        );

        $this->assertStringNotContainsString(
            $temporary,
            serialize(session()->all())
        );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_guest_cannot_reset_password(): void
    {
        $coach = $this->account('coach');

        $this->postJson(
            $this->endpoint($coach),
            $this->payload()
        )->assertUnauthorized();
    }
}
