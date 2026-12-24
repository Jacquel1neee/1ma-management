<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_active_account_can_login(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('TestPassword123!'),
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'TestPassword123!',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_inactive_account_cannot_login(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('TestPassword123!'),
            'is_active' => false,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'TestPassword123!',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_inactive_account_cannot_use_remember_me(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('TestPassword123!'),
            'is_active' => false,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'TestPassword123!',
            'remember' => 'on',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_deactivated_staff_session_is_blocked(): void
    {
        $user = User::factory()->create();

        $user->assignRole('coach');

        $this->actingAs($user)
            ->get('/admin')
            ->assertOk();

        $user->forceFill([
            'is_active' => false,
        ])->save();

        $this->get('/admin')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_inactive_member_cannot_access_member_portal(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
        ]);

        $user->assignRole('parent');

        $this->actingAs($user)
            ->get('/member')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_inactive_account_json_request_is_forbidden(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
        ]);

        $user->assignRole('coach');

        $this->actingAs($user)
            ->getJson('/admin')
            ->assertForbidden();

        $this->assertGuest();
    }

    public function test_successful_login_records_last_login_at(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('TestPassword123!'),
        ]);

        $this->assertNull($user->last_login_at);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'TestPassword123!',
        ])->assertRedirect('/dashboard');

        $this->assertNotNull(
            $user->fresh()->last_login_at
        );
    }

    public function test_failed_login_does_not_record_last_login(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('TestPassword123!'),
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'WrongPassword123!',
        ])->assertSessionHasErrors('email');

        $this->assertNull(
            $user->fresh()->last_login_at
        );
    }
}
