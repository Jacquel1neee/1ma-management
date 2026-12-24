<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\ActiveRoleAuthorization;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ActiveRoleAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        Route::middleware('web')
            ->get('/__test/authorization', function (
                ActiveRoleAuthorization $authorization
            ) {
                $user = auth()->user();

                abort_unless($user instanceof User, 401);

                return response()->json([
                    'role' => $authorization->role($user),
                    'permissions' => $authorization
                        ->permissions($user)->all(),
                    'permission_count' => $authorization
                        ->permissions($user)->count(),
                    'management' => $authorization
                        ->isManagement($user),
                    'staff' => $authorization
                        ->isStaff($user),
                    'rank' => $authorization
                        ->rank($user),
                    'payroll_all' => $authorization
                        ->allows($user, 'payroll.view-all'),
                    'payroll_own' => $authorization
                        ->allows($user, 'payroll.view-own'),
                ]);
            });
    }

    private function account(array $roles): User
    {
        $user = User::factory()->create();

        $user->assignRole($roles);

        return $user;
    }

    private function context(
        User $user,
        string $role
    ): array {
        return [
            config('active-role.session_key') => [
                'user_id' => $user->getKey(),
                'role' => $role,
            ],
        ];
    }

    public function test_default_coach_has_isolated_permissions(): void
    {
        $user = $this->account([
            'developer',
            'admin',
            'coach',
        ]);

        $this->actingAs($user)
            ->getJson('/__test/authorization')
            ->assertOk()
            ->assertJsonPath('role', 'coach')
            ->assertJsonPath('permission_count', 20)
            ->assertJsonPath('management', false)
            ->assertJsonPath('staff', true)
            ->assertJsonPath('rank', 100)
            ->assertJsonPath('payroll_all', false)
            ->assertJsonPath('payroll_own', true);
    }

    public function test_developer_context_has_no_business_permissions(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->withSession($this->context($user, 'developer'))
            ->getJson('/__test/authorization')
            ->assertOk()
            ->assertJsonPath('role', 'developer')
            ->assertJsonPath('permission_count', 0)
            ->assertJsonPath('management', false)
            ->assertJsonPath('rank', 400)
            ->assertJsonPath('payroll_all', false);
    }

    public function test_parent_context_is_not_staff(): void
    {
        $user = $this->account([
            'developer',
            'parent',
        ]);

        $this->actingAs($user)
            ->withSession($this->context($user, 'parent'))
            ->getJson('/__test/authorization')
            ->assertOk()
            ->assertJsonPath('role', 'parent')
            ->assertJsonPath('permission_count', 12)
            ->assertJsonPath('management', false)
            ->assertJsonPath('staff', false)
            ->assertJsonPath('payroll_all', false);
    }

    public function test_unassigned_role_has_no_permissions(): void
    {
        $user = $this->account(['coach']);

        $this->actingAs($user)
            ->withSession($this->context($user, 'developer'))
            ->getJson('/__test/authorization')
            ->assertOk()
            ->assertJsonPath('role', null)
            ->assertJsonPath('permission_count', 0)
            ->assertJsonPath('management', false)
            ->assertJsonPath('staff', false);
    }

    public function test_legacy_direct_permissions_are_ignored(): void
    {
        $user = $this->account(['coach']);

        $user->givePermissionTo('payroll.view-all');

        $this->actingAs($user)
            ->getJson('/__test/authorization')
            ->assertOk()
            ->assertJsonPath('permission_count', 20)
            ->assertJsonPath('payroll_all', false);
    }

    public function test_other_user_cannot_borrow_active_context(): void
    {
        $first = $this->account(['developer']);

        $second = $this->account(['developer']);

        Route::middleware('web')
            ->get('/__test/other-user', function (
                ActiveRoleAuthorization $authorization
            ) use ($second) {
                return response()->json([
                    'role' => $authorization->role($second),
                    'allowed' => $authorization->allows(
                        $second,
                        'payroll.view-all'
                    ),
                ]);
            });

        $this->actingAs($first)
            ->getJson('/__test/other-user')
            ->assertOk()
            ->assertJsonPath('role', null)
            ->assertJsonPath('allowed', false);
    }

    public function test_missing_request_context_denies_permission(): void
    {
        $user = $this->account(['developer']);

        $authorization = app(
            ActiveRoleAuthorization::class
        );

        $this->assertNull(
            $authorization->role($user)
        );

        $this->assertFalse(
            $authorization->allows(
                $user,
                'payroll.view-all'
            )
        );
    }

    public function test_revoked_role_is_denied_during_request(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        Route::middleware('web')
            ->get('/__test/revoked-role', function (
                ActiveRoleAuthorization $authorization
            ) {
                $user = auth()->user();

                $user->removeRole('developer');

                return response()->json([
                    'role' => $authorization->role($user),
                    'allowed' => $authorization->allows(
                        $user,
                        'payroll.view-all'
                    ),
                ]);
            });

        $this->actingAs($user)
            ->withSession($this->context($user, 'developer'))
            ->getJson('/__test/revoked-role')
            ->assertOk()
            ->assertJsonPath('role', null)
            ->assertJsonPath('allowed', false);
    }

    public function test_deactivated_account_is_denied_during_request(): void
    {
        $user = $this->account(['developer']);

        Route::middleware('web')
            ->get('/__test/deactivated-role', function (
                ActiveRoleAuthorization $authorization
            ) {
                $user = auth()->user();

                User::query()
                    ->whereKey($user->getKey())
                    ->update(['is_active' => false]);

                return response()->json([
                    'role' => $authorization->role($user),
                    'allowed' => $authorization->allows(
                        $user,
                        'payroll.view-all'
                    ),
                ]);
            });

        $this->actingAs($user)
            ->getJson('/__test/deactivated-role')
            ->assertOk()
            ->assertJsonPath('role', null)
            ->assertJsonPath('allowed', false);
    }
}
