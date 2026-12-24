<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ForcePasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private const TEMP_PASSWORD = 'TestTemporary123!';

    private const NEW_PASSWORD = 'TestNewPassword456!';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function createStaff(
        bool $mustChange = true
    ): User {
        $user = User::factory()->create([
            'password' => Hash::make(self::TEMP_PASSWORD),
            'is_active' => true,
            'must_change_password' => $mustChange,
        ]);

        $user->assignRole('coach');

        return $user;
    }

    private function passwordData(
        array $overrides = []
    ): array {
        return array_merge([
            'current_password' => self::TEMP_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ], $overrides);
    }

    public function test_guest_cannot_access_password_change(): void
    {
        $this->get('/account/change-password')
            ->assertRedirect('/login');
    }

    public function test_temporary_password_login_requires_change(): void
    {
        $user = $this->createStaff();

        $this->post('/login', [
            'email' => $user->email,
            'password' => self::TEMP_PASSWORD,
        ])->assertRedirect('/dashboard');

        $this->get('/dashboard')
            ->assertRedirect('/account/change-password');
    }

    public function test_required_password_change_page_renders(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->get('/account/change-password')
            ->assertOk()
            ->assertSee('Secure your account')
            ->assertSee('Current password')
            ->assertSee('New password');
    }

    public function test_staff_cannot_bypass_password_change(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->get('/admin')
            ->assertRedirect('/account/change-password');
    }

    public function test_member_cannot_bypass_password_change(): void
    {
        $user = $this->createStaff();

        $user->assignRole('parent');

        $this->actingAs($user)
            ->get('/member')
            ->assertRedirect('/account/change-password');
    }

    public function test_json_request_requires_password_change(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->getJson('/admin')
            ->assertForbidden()
            ->assertJsonPath(
                'code',
                'PASSWORD_CHANGE_REQUIRED'
            );
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData([
                    'current_password' => 'WrongPassword123!',
                ])
            )
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(
            $user->fresh()->must_change_password
        );

        $this->assertTrue(Hash::check(
            self::TEMP_PASSWORD,
            $user->fresh()->password
        ));
    }

    public function test_short_password_is_rejected(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData([
                    'password' => 'Short123',
                    'password_confirmation' => 'Short123',
                ])
            )
            ->assertSessionHasErrors('password');
    }

    public function test_password_without_numbers_is_rejected(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData([
                    'password' => 'LettersOnlyPassword',
                    'password_confirmation' => 'LettersOnlyPassword',
                ])
            )
            ->assertSessionHasErrors('password');
    }

    public function test_same_password_is_rejected(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData([
                    'password' => self::TEMP_PASSWORD,
                    'password_confirmation' => self::TEMP_PASSWORD,
                ])
            )
            ->assertSessionHasErrors('password');
    }

    public function test_password_confirmation_must_match(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData([
                    'password_confirmation' => 'MismatchPassword123!',
                ])
            )
            ->assertSessionHasErrors('password');
    }

    public function test_password_over_72_bytes_is_rejected(): void
    {
        $user = $this->createStaff();

        $password = str_repeat('界', 25).'A1';

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData([
                    'password' => $password,
                    'password_confirmation' => $password,
                ])
            )
            ->assertSessionHasErrors('password');
    }

    public function test_successful_change_unlocks_dashboard(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData()
            )
            ->assertRedirect('/dashboard');

        $user->refresh();

        $this->assertFalse(
            $user->must_change_password
        );

        $this->assertTrue(Hash::check(
            self::NEW_PASSWORD,
            $user->password
        ));

        $this->assertFalse(Hash::check(
            self::TEMP_PASSWORD,
            $user->password
        ));

        $this->assertAuthenticatedAs($user);

        $this->get('/admin')->assertOk();
    }

    public function test_normal_account_does_not_require_change(): void
    {
        $user = $this->createStaff(false);

        $this->actingAs($user)
            ->get('/account/change-password')
            ->assertRedirect('/dashboard');

        $this->post(
            '/account/change-password',
            $this->passwordData()
        )->assertRedirect('/dashboard');

        $this->assertTrue(Hash::check(
            self::TEMP_PASSWORD,
            $user->fresh()->password
        ));

        $this->get('/admin')->assertOk();
    }

    public function test_user_can_logout_before_changing_password(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect();

        $this->assertGuest();
    }

    public function test_password_change_revokes_old_remember_token(): void
    {
        $user = $this->createStaff();

        $user->forceFill([
            'remember_token' => 'old-test-remember-token',
        ])->save();

        $oldToken = $user->remember_token;

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData()
            )
            ->assertRedirect('/dashboard');

        $this->assertNotEmpty(
            $user->fresh()->remember_token
        );

        $this->assertNotSame(
            $oldToken,
            $user->fresh()->remember_token
        );
    }

    public function test_password_change_deletes_other_database_sessions(): void
    {
        config([
            'session.driver' => 'database',
            'session.connection' => null,
            'session.table' => 'sessions',
        ]);

        app('session')->forgetDrivers();

        $user = $this->createStaff();

        $otherUser = $this->createStaff(false);

        DB::table('sessions')->insert([
            [
                'id' => 'old-device-session-one',
                'user_id' => $user->id,
                'payload' => '',
                'last_activity' => time(),
            ],
            [
                'id' => 'old-device-session-two',
                'user_id' => $user->id,
                'payload' => '',
                'last_activity' => time(),
            ],
            [
                'id' => 'unrelated-user-session',
                'user_id' => $otherUser->id,
                'payload' => '',
                'last_activity' => time(),
            ],
        ]);

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData()
            )
            ->assertRedirect('/dashboard');

        $this->assertDatabaseMissing('sessions', [
            'id' => 'old-device-session-one',
        ]);

        $this->assertDatabaseMissing('sessions', [
            'id' => 'old-device-session-two',
        ]);

        $this->assertDatabaseHas('sessions', [
            'id' => 'unrelated-user-session',
        ]);
    }

    public function test_old_password_cannot_login_after_change(): void
    {
        $user = $this->createStaff();

        $this->actingAs($user)
            ->post(
                '/account/change-password',
                $this->passwordData()
            )
            ->assertRedirect('/dashboard');

        $this->post('/logout');

        $this->assertGuest();

        $this->post('/login', [
            'email' => $user->email,
            'password' => self::TEMP_PASSWORD,
        ])->assertSessionHasErrors('email');

        $this->assertGuest();

        $this->post('/login', [
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }
}
