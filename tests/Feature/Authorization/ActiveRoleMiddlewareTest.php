<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ActiveRoleMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        Route::middleware('web')
            ->get('/__test/active-role', function (
                Request $request
            ) {
                return response()->json([
                    'active_role' => $request
                        ->attributes
                        ->get('active_role'),
                ]);
            });
    }

    private function account(array $roles): User
    {
        $user = User::factory()->create();

        $user->assignRole($roles);

        return $user;
    }

    private function key(): string
    {
        return config('active-role.session_key');
    }

    public function test_guest_has_no_active_role(): void
    {
        $this->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', null)
            ->assertSessionMissing($this->key());
    }

    public function test_default_role_is_initialized(): void
    {
        $user = $this->account([
            'developer',
            'admin',
            'coach',
        ]);

        $this->actingAs($user)
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', 'coach')
            ->assertSessionHas($this->key(), [
                'user_id' => $user->getKey(),
                'role' => 'coach',
            ]);
    }

    public function test_single_role_is_initialized(): void
    {
        $user = $this->account(['owner']);

        $this->actingAs($user)
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', 'owner');
    }

    public function test_existing_valid_role_is_preserved(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->withSession([
                $this->key() => [
                    'user_id' => $user->getKey(),
                    'role' => 'developer',
                ],
            ])
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath(
                'active_role',
                'developer'
            );
    }

    public function test_unassigned_role_is_not_resolved(): void
    {
        $user = $this->account(['coach']);

        $this->actingAs($user)
            ->withSession([
                $this->key() => [
                    'user_id' => $user->getKey(),
                    'role' => 'developer',
                ],
            ])
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', null);
    }

    public function test_revoked_role_is_not_resolved(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $user->removeRole('developer');

        $this->actingAs($user)
            ->withSession([
                $this->key() => [
                    'user_id' => $user->getKey(),
                    'role' => 'developer',
                ],
            ])
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', null);
    }

    public function test_other_account_context_is_rejected(): void
    {
        $first = $this->account(['developer']);

        $second = $this->account(['developer']);

        $this->actingAs($second)
            ->withSession([
                $this->key() => [
                    'user_id' => $first->getKey(),
                    'role' => 'developer',
                ],
            ])
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', null);
    }

    public function test_malformed_context_is_rejected(): void
    {
        $user = $this->account(['developer']);

        $this->actingAs($user)
            ->withSession([
                $this->key() => 'developer',
            ])
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', null);
    }

    public function test_account_without_role_has_no_context(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/__test/active-role')
            ->assertOk()
            ->assertJsonPath('active_role', null)
            ->assertSessionMissing($this->key());
    }

    public function test_request_parameters_cannot_switch_role(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->getJson(
                '/__test/active-role?active_role=developer&role=developer'
            )
            ->assertOk()
            ->assertJsonPath('active_role', 'coach');
    }

    public function test_inactive_account_is_blocked(): void
    {
        $user = $this->account(['developer']);

        $user->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->actingAs($user)
            ->getJson('/__test/active-role')
            ->assertForbidden();
    }

    public function test_temporary_password_account_is_blocked(): void
    {
        $user = $this->account(['developer']);

        $user->forceFill([
            'must_change_password' => true,
        ])->saveOrFail();

        $this->actingAs($user)
            ->getJson('/__test/active-role')
            ->assertForbidden()
            ->assertJsonPath(
                'code',
                'PASSWORD_CHANGE_REQUIRED'
            );
    }
}
