<?php

namespace Tests\Feature\Management;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\StaffCreationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class StaffCreationTest extends TestCase
{
    use InteractsWithActiveRoles, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(
        string $role,
        array $attributes = []
    ): User {
        $user = User::factory()->create($attributes);

        $user->assignRole($role);
        $this->activateRole($user);

        return $user;
    }

    private function service(): StaffCreationService
    {
        return app(StaffCreationService::class);
    }

    private function data(array $overrides = []): array
    {
        return array_replace([
            'name' => 'New Coach',
            'email' => 'new-coach@example.test',
            'role' => 'coach',
        ], $overrides);
    }

    public function test_management_can_create_coach(): void
    {
        $actor = $this->account('admin');

        $result = $this->service()->create(
            $actor,
            $this->data()
        );

        $user = $result['user']->fresh();

        $this->assertTrue($user->hasRole('coach'));
        $this->assertTrue($user->isActive());
        $this->assertTrue($user->must_change_password);
        $this->assertSame($actor->id, $user->created_by);
        $this->assertCount(20, $user->getAllPermissions());
        $this->assertDatabaseCount('users', 2);
    }

    public function test_management_can_create_admin(): void
    {
        $actor = $this->account('owner');

        $result = $this->service()->create(
            $actor,
            $this->data(['role' => 'admin'])
        );

        $this->assertTrue(
            $result['user']->hasRole('admin')
        );

        $this->assertCount(
            77,
            $result['user']->getAllPermissions()
        );
    }

    public function test_temporary_password_is_securely_hashed(): void
    {
        $actor = $this->account('developer');

        $result = $this->service()->create(
            $actor,
            $this->data()
        );

        $password = $result['temporary_password'];

        $this->assertGreaterThanOrEqual(
            12,
            strlen($password)
        );

        $this->assertNotSame(
            $password,
            $result['user']->password
        );

        $this->assertTrue(
            Hash::check(
                $password,
                $result['user']->password
            )
        );
    }

    public function test_creation_is_recorded_without_password(): void
    {
        $actor = $this->account('admin');

        $result = $this->service()->create(
            $actor,
            $this->data()
        );

        $log = AuditLog::query()->sole();

        $this->assertSame('staff', $log->module);
        $this->assertSame('created', $log->action);
        $this->assertSame($actor->id, $log->actor_id);

        $this->assertSame(
            $result['user']->id,
            $log->subject_id
        );

        $this->assertSame(
            ['coach'],
            $log->new_values['roles']
        );

        $this->assertStringNotContainsString(
            $result['temporary_password'],
            $log->toJson()
        );

        $this->assertStringNotContainsString(
            $result['user']->password,
            $log->toJson()
        );
    }

    public function test_default_coach_cannot_create_staff(): void
    {
        $actor = $this->account('coach');

        $this->expectException(
            AuthorizationException::class
        );

        $this->service()->create(
            $actor,
            $this->data()
        );
    }

    public function test_delegated_coach_can_create_coach(): void
    {
        $actor = $this->account('coach');

        $this->grantRolePermissions($actor, 'staff.create-coach');

        $result = $this->service()->create(
            $actor,
            $this->data()
        );

        $this->assertTrue(
            $result['user']->hasRole('coach')
        );

        $this->assertFalse(
            $result['user']->hasPermissionTo('staff.create-coach')
        );
    }

    public function test_coach_cannot_create_admin(): void
    {
        $actor = $this->account('coach');

        $this->grantRolePermissions($actor, 'staff.create-admin');

        $this->expectException(
            AuthorizationException::class
        );

        $this->service()->create(
            $actor,
            $this->data(['role' => 'admin'])
        );
    }

    public function test_protected_roles_cannot_be_created(): void
    {
        $actor = $this->account('developer');

        foreach (['owner', 'developer'] as $role) {

            try {
                $this->service()->create(
                    $actor,
                    $this->data(['role' => $role])
                );

                $this->fail(
                    'Protected role was accepted.'
                );

            } catch (ValidationException $exception) {

                $this->assertArrayHasKey(
                    'role',
                    $exception->errors()
                );
            }
        }

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_inactive_actor_cannot_create_staff(): void
    {
        $actor = $this->account('admin', [
            'is_active' => false,
        ]);

        $this->expectException(
            AuthorizationException::class
        );

        $this->service()->create(
            $actor,
            $this->data()
        );
    }

    public function test_temporary_password_actor_cannot_create_staff(): void
    {
        $actor = $this->account('admin', [
            'must_change_password' => true,
        ]);

        $this->expectException(
            AuthorizationException::class
        );

        $this->service()->create(
            $actor,
            $this->data()
        );
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $actor = $this->account('admin');

        User::factory()->create([
            'email' => 'new-coach@example.test',
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->service()->create(
            $actor,
            $this->data()
        );
    }

    public function test_email_and_name_are_normalized(): void
    {
        $actor = $this->account('admin');

        $result = $this->service()->create(
            $actor,
            $this->data([
                'name' => '  New Coach  ',
                'email' => '  NEW-COACH@EXAMPLE.TEST  ',
            ])
        );

        $this->assertSame(
            'New Coach',
            $result['user']->name
        );

        $this->assertSame(
            'new-coach@example.test',
            $result['user']->email
        );
    }

    public function test_untrusted_account_fields_are_ignored(): void
    {
        $actor = $this->account('admin');

        $result = $this->service()->create(
            $actor,
            $this->data([
                'is_active' => false,
                'must_change_password' => false,
                'created_by' => 999,
                'password' => 'UntrustedPassword123!',
                'permissions' => ['payroll.view-all'],
            ])
        );

        $user = $result['user'];

        $this->assertTrue($user->isActive());
        $this->assertTrue($user->must_change_password);
        $this->assertSame($actor->id, $user->created_by);

        $this->assertFalse(
            $user->hasPermissionTo('payroll.view-all')
        );

        $this->assertFalse(
            Hash::check(
                'UntrustedPassword123!',
                $user->password
            )
        );
    }

    public function test_audit_failure_rolls_back_account_creation(): void
    {
        $actor = $this->account('admin');

        $this->mock(
            AuditLogService::class,
            function ($mock) {
                $mock->shouldReceive('record')
                    ->once()
                    ->andThrow(
                        new RuntimeException(
                            'Simulated audit failure.'
                        )
                    );
            }
        );

        try {

            $this->service()->create(
                $actor,
                $this->data()
            );

            $this->fail(
                'Creation should have failed.'
            );

        } catch (RuntimeException $exception) {

            $this->assertSame(
                'Simulated audit failure.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('users', 1);

        $this->assertDatabaseMissing('users', [
            'email' => 'new-coach@example.test',
        ]);

        $this->assertDatabaseCount('audit_logs', 0);
    }
}
