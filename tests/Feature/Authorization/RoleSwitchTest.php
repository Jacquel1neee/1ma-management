<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RoleSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(
        array $roles,
        array $attributes = []
    ): User {
        $user = User::factory()->create(
            array_merge([
                'password' => Hash::make(
                    'TestingPassword123!'
                ),
            ], $attributes)
        );

        $user->assignRole($roles);

        return $user;
    }

    private function payload(
        string $role,
        string $password = 'TestingPassword123!'
    ): array {
        return [
            'role' => $role,
            'password' => $password,
        ];
    }

    public function test_guest_cannot_switch_role(): void
    {
        $this->postJson(
            '/account/switch-role',
            $this->payload('developer')
        )->assertUnauthorized();
    }

    public function test_available_roles_are_account_specific(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->getJson('/account/roles')
            ->assertOk()
            ->assertJsonPath('active_role', 'coach')
            ->assertJsonCount(2, 'available_roles')
            ->assertJsonMissing([
                'name' => 'owner',
            ]);
    }

    public function test_account_can_switch_to_assigned_role(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('developer')
            )
            ->assertOk()
            ->assertJsonPath(
                'active_role',
                'developer'
            )
            ->assertSessionHas(
                config('active-role.session_key'),
                [
                    'user_id' => $user->id,
                    'role' => 'developer',
                ]
            );
    }

    public function test_account_cannot_switch_to_unassigned_role(): void
    {
        $user = $this->account(['coach']);

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('developer')
            )
            ->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload(
                    'developer',
                    'WrongPassword123!'
                )
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_password_is_required(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->postJson('/account/switch-role', [
                'role' => 'developer',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_invalid_role_is_rejected(): void
    {
        $user = $this->account(['coach']);

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('superadmin')
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
    }

    public function test_inactive_account_cannot_switch(): void
    {
        $user = $this->account(
            ['developer', 'coach'],
            ['is_active' => false]
        );

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('developer')
            )
            ->assertForbidden();
    }

    public function test_temporary_password_account_cannot_switch(): void
    {
        $user = $this->account(
            ['developer', 'coach'],
            ['must_change_password' => true]
        );

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('developer')
            )
            ->assertForbidden();
    }

    public function test_role_switch_is_audited_without_password(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('developer')
            )
            ->assertOk();

        $log = AuditLog::query()->sole();

        $this->assertSame(
            'role_switched',
            $log->action
        );

        $this->assertSame(
            'coach',
            $log->old_values['active_role']
        );

        $this->assertSame(
            'developer',
            $log->new_values['active_role']
        );

        $this->assertStringNotContainsString(
            'TestingPassword123!',
            $log->toJson()
        );
    }

    public function test_member_role_returns_member_destination(): void
    {
        $user = $this->account([
            'coach',
            'parent',
        ]);

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('parent')
            )
            ->assertOk()
            ->assertJsonPath(
                'redirect',
                route('member.dashboard')
            );
    }

    public function test_revoked_role_cannot_be_selected(): void
    {
        $user = $this->account([
            'developer',
            'coach',
        ]);

        $user->removeRole('developer');

        $this->actingAs($user)
            ->postJson(
                '/account/switch-role',
                $this->payload('developer')
            )
            ->assertForbidden();
    }
}
