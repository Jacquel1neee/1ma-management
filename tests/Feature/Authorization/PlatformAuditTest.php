<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformAuditService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlatformAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'platform.monitoring_enabled' => true,
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
        ]);
    }

    private function makeAccount(
        string $role = 'developer'
    ): User {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole($role);

        return $user;
    }

    public function test_platform_entry_is_audited_independently(): void
    {
        $user = $this->makeAccount();

        $before = DB::table('audit_logs')->count();

        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'platform_entered',
        ]);

        $this->assertDatabaseCount('audit_logs', $before);
    }

    public function test_platform_exit_is_audited(): void
    {
        $user = $this->makeAccount();

        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertRedirect(route('platform.dashboard'));

        $this->post('/platform/leave', [
            'password' => 'PlatformTest123!',
        ])->assertRedirect('/account/select-role');

        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'platform_left',
        ]);

        $this->assertDatabaseCount(
            'platform_audit_logs', 2
        );
    }

    public function test_failed_entry_does_not_record_success(): void
    {
        $this->actingAs($this->makeAccount())
            ->postJson('/platform/enter', [
                'password' => 'WrongPassword',
            ])->assertForbidden();

        $this->assertDatabaseCount(
            'platform_audit_logs', 1
        );

        $this->assertDatabaseHas('platform_audit_logs', [
            'action' => 'platform_entry_failed',
        ]);

        $this->assertDatabaseMissing('platform_audit_logs', [
            'action' => 'platform_entered',
        ]);
    }

    public function test_failed_exit_does_not_record_success(): void
    {
        $user = $this->makeAccount();

        $this->actingAs($user)
            ->post('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])->assertRedirect(route('platform.dashboard'));

        $this->postJson('/platform/leave', [
            'password' => 'WrongPassword',
        ])->assertForbidden();

        $this->assertDatabaseMissing(
            'platform_audit_logs',
            ['action' => 'platform_left']
        );

        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $user->id,
            'action' => 'platform_exit_failed',
        ]);
    }

    public function test_audit_schema_contains_no_business_data(): void
    {
        $columns = Schema::getColumnListing(
            'platform_audit_logs'
        );

        $this->assertEqualsCanonicalizing([
            'id',
            'actor_id',
            'action',
            'created_at',
        ], $columns);
    }

    public function test_unknown_audit_action_is_rejected(): void
    {
        $this->expectException(
            \InvalidArgumentException::class
        );

        app(PlatformAuditService::class)->record(
            $this->makeAccount(),
            'students_updated'
        );
    }

    public function test_owner_cannot_create_platform_audit(): void
    {
        $this->actingAs($this->makeAccount('owner'))
            ->postJson('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])->assertForbidden();

        $this->assertDatabaseCount(
            'platform_audit_logs', 0
        );
    }

    public function test_audit_failure_does_not_grant_platform_access(): void
    {
        $user = $this->makeAccount();

        $this->mock(PlatformAuditService::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(
                new \RuntimeException('Audit unavailable')
            );

        $this->actingAs($user)
            ->postJson('/platform/enter', [
                'password' => 'PlatformTest123!',
            ])
            ->assertStatus(500)
            ->assertSessionMissing(
                config('platform.session_key')
            );

        $this->getJson('/platform/dashboard')
            ->assertForbidden();
    }
}
