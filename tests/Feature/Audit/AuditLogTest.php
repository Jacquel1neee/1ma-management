<?php

namespace Tests\Feature\Audit;

use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function service(): AuditLogService
    {
        return app(AuditLogService::class);
    }

    public function test_staff_creation_can_be_recorded(): void
    {
        $actor = User::factory()->create();

        $target = User::factory()->create();

        $log = $this->service()->record(
            module: 'staff',
            action: 'created',
            actor: $actor,
            subject: $target,
            newValues: [
                'name' => $target->name,
                'roles' => ['coach'],
                'is_active' => true,
            ]
        );

        $this->assertDatabaseCount('audit_logs', 1);

        $this->assertSame($actor->id, $log->actor_id);

        $this->assertSame($target->id, $log->subject_id);

        $this->assertSame('staff', $log->module);

        $this->assertSame('created', $log->action);

        $this->assertSame(
            ['coach'],
            $log->new_values['roles']
        );

        $this->assertTrue($log->new_values['is_active']);
    }

    public function test_old_and_new_values_are_preserved(): void
    {
        $log = $this->service()->record(
            module: 'staff',
            action: 'updated',
            oldValues: ['name' => 'Old Name'],
            newValues: ['name' => 'New Name']
        );

        $this->assertSame(
            'Old Name',
            $log->fresh()->old_values['name']
        );

        $this->assertSame(
            'New Name',
            $log->fresh()->new_values['name']
        );
    }

    public function test_sensitive_and_unknown_fields_are_excluded(): void
    {
        $values = [
            'name' => 'Test Coach',
            'password' => 'test-secret',
            'password_hash' => 'test-hash',
            'remember_token' => 'test-token',
            'api_key' => 'test-api-key',
            'otp' => '123456',
            'session_payload' => 'test-session',
            'unknown_field' => 'unknown-value',
        ];

        $log = $this->service()->record(
            module: 'staff',
            action: 'updated',
            oldValues: $values,
            newValues: $values
        );

        $this->assertSame(
            ['name' => 'Test Coach'],
            $log->fresh()->old_values
        );

        $this->assertSame(
            ['name' => 'Test Coach'],
            $log->fresh()->new_values
        );
    }

    public function test_nested_values_in_permission_lists_are_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->service()->record(
            module: 'permissions',
            action: 'granted',
            newValues: [
                'permissions' => [
                    ['password' => 'test-secret'],
                ],
            ]
        );
    }

    public function test_permission_lists_are_normalized(): void
    {
        $log = $this->service()->record(
            module: 'permissions',
            action: 'granted',
            newValues: [
                'permissions' => [
                    'payroll.view-all',
                    'payments.approve',
                    'payments.approve',
                ],
            ]
        );

        $this->assertSame(
            [
                'payments.approve',
                'payroll.view-all',
            ],
            $log->new_values['permissions']
        );
    }

    public function test_unknown_module_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->service()->record(
            module: 'unknown',
            action: 'created'
        );
    }

    public function test_unknown_action_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->service()->record(
            module: 'staff',
            action: 'unknown'
        );
    }

    public function test_request_metadata_can_be_recorded(): void
    {
        $request = Request::create(
            '/admin/staff',
            'POST',
            [],
            [],
            [],
            [
                'REMOTE_ADDR' => '192.0.2.10',
                'HTTP_USER_AGENT' => '1MA Test Browser',
            ]
        );

        $log = $this->service()->record(
            module: 'staff',
            action: 'created',
            request: $request
        );

        $this->assertSame(
            '192.0.2.10',
            $log->ip_address
        );

        $this->assertSame(
            '1MA Test Browser',
            $log->user_agent
        );
    }

    public function test_request_metadata_can_be_disabled(): void
    {
        config([
            'audit.capture_ip_address' => false,
            'audit.capture_user_agent' => false,
        ]);

        $request = Request::create(
            '/admin/staff',
            'POST'
        );

        $log = $this->service()->record(
            module: 'staff',
            action: 'created',
            request: $request
        );

        $this->assertNull($log->ip_address);

        $this->assertNull($log->user_agent);
    }

    public function test_audit_log_cannot_be_updated_through_model(): void
    {
        $log = $this->service()->record(
            module: 'staff',
            action: 'created'
        );

        $this->expectException(LogicException::class);

        $log->forceFill([
            'action' => 'updated',
        ])->save();
    }

    public function test_audit_log_cannot_be_deleted_through_model(): void
    {
        $log = $this->service()->record(
            module: 'staff',
            action: 'created'
        );

        $this->expectException(LogicException::class);

        $log->delete();
    }

    public function test_audit_log_rolls_back_with_business_transaction(): void
    {
        $user = User::factory()->create([
            'name' => 'Original Name',
        ]);

        try {

            DB::transaction(function () use ($user) {

                $user->forceFill([
                    'name' => 'Changed Name',
                ])->save();

                $this->service()->record(
                    module: 'staff',
                    action: 'updated',
                    subject: $user,
                    oldValues: [
                        'name' => 'Original Name',
                    ],
                    newValues: [
                        'name' => 'Changed Name',
                    ]
                );

                throw new RuntimeException(
                    'Simulated transaction failure.'
                );
            });

            $this->fail('Transaction should have failed.');

        } catch (RuntimeException $exception) {

            $this->assertSame(
                'Simulated transaction failure.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('audit_logs', 0);

        $this->assertSame(
            'Original Name',
            $user->fresh()->name
        );
    }
}
