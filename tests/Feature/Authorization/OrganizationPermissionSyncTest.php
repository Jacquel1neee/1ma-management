<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Models\UserRolePermission;
use App\Services\OrganizationContext;
use App\Services\OrganizationPermissionSyncService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationPermissionSyncTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->organization = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();
    }

    private function sync(User $user): void
    {
        DB::transaction(function () use ($user) {
            app(OrganizationPermissionSyncService::class)
                ->sync($user);
        });
    }

    private function membership(User $user): OrganizationMembership
    {
        return OrganizationMembership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }

    public function test_new_staff_membership_is_created(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        $this->sync($user);

        $this->assertTrue($this->membership($user)->is_active);

        $this->assertSame(
            ['coach'],
            $this->membership($user)
                ->assignedRoles()
                ->with('role')
                ->get()
                ->pluck('role.name')
                ->all()
        );
    }

    public function test_additional_role_is_synchronized(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        $this->sync($user);

        $user->assignRole('admin');

        $this->sync($user);

        $this->assertCount(
            2,
            $this->membership($user)->assignedRoles
        );
    }

    public function test_removed_role_is_synchronized(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach', 'admin');

        $this->sync($user);

        $user->removeRole('admin');

        $this->sync($user);

        $this->assertSame(
            ['coach'],
            $this->membership($user)
                ->assignedRoles()
                ->with('role')
                ->get()
                ->pluck('role.name')
                ->all()
        );
    }

    public function test_custom_permission_grant_and_revocation(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        $grant = new UserRolePermission;

        $grant->forceFill([
            'user_id' => $user->id,
            'role_id' => Role::findByName('coach', 'web')->id,
            'permission_id' => Permission::findByName(
                'payroll.view-all',
                'web'
            )->id,
        ])->saveOrFail();

        $this->sync($user);

        $context = app(OrganizationContext::class);

        $this->assertContains(
            'payroll.view-all',
            $context->permissionsFor(
                $user,
                $this->organization->id,
                'coach'
            )
        );

        $grant->delete();

        $this->sync($user);

        $this->assertNotContains(
            'payroll.view-all',
            $context->permissionsFor(
                $user,
                $this->organization->id,
                'coach'
            )
        );
    }

    public function test_account_deactivation_is_synchronized(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        $this->sync($user);

        $user->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->sync($user);

        $this->assertFalse(
            $this->membership($user)->is_active
        );
    }

    public function test_account_reactivation_is_synchronized(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        $user->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->sync($user);

        $user->forceFill([
            'is_active' => true,
        ])->saveOrFail();

        $this->sync($user);

        $this->assertTrue(
            $this->membership($user)->is_active
        );
    }

    public function test_repeated_sync_does_not_duplicate_records(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        $this->sync($user);
        $this->sync($user);

        $this->assertSame(
            1,
            OrganizationMembership::query()
                ->where('user_id', $user->id)
                ->count()
        );

        $this->assertCount(
            1,
            $this->membership($user)->assignedRoles
        );
    }

    public function test_sync_is_blocked_with_multiple_organizations(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        $other = new Organization;

        $other->forceFill([
            'name' => 'Test Organization B',
            'slug' => 'test-organization-b',
            'student_code_prefix' => 'TEST',
            'is_active' => true,
        ])->saveOrFail();

        $this->expectException(LogicException::class);

        $this->sync($user);
    }

    public function test_sync_is_blocked_when_switching_is_enabled(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        config(['organization.switching_enabled' => true]);

        $this->expectException(LogicException::class);

        $this->sync($user);
    }

    public function test_sync_requires_transaction(): void
    {
        // RefreshDatabase already opens a test transaction.
        // Mock the transaction level to verify the guard.
        $user = User::factory()->create();

        DB::shouldReceive('transactionLevel')
            ->once()
            ->andReturn(0);

        $this->expectException(LogicException::class);

        app(OrganizationPermissionSyncService::class)
            ->sync($user);
    }

    public function test_sync_rolls_back_with_transaction(): void
    {
        $user = User::factory()->create();
        $user->assignRole('coach');

        try {
            DB::transaction(function () use ($user) {
                app(OrganizationPermissionSyncService::class)
                    ->sync($user);

                throw new LogicException('Test rollback');
            });
        } catch (LogicException $exception) {
            $this->assertSame(
                'Test rollback',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['user_id' => $user->id]
        );
    }
}
