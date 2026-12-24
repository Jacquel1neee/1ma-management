<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\OrganizationPermissionSyncService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class OrganizationPermissionWriteTest extends TestCase
{
    use InteractsWithActiveRoles;
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->organization = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->coach = User::factory()->create();
        $this->coach->assignRole('coach');

        DB::transaction(function () {
            $sync = app(OrganizationPermissionSyncService::class);

            $sync->sync($this->admin);
            $sync->sync($this->coach);
        });

        $this->activateRole($this->admin, 'admin');
    }

    private function membership(User $user): OrganizationMembership
    {
        return OrganizationMembership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }

    public function test_staff_creation_writes_organization_membership(): void
    {
        $email = 'integration-coach@example.test';

        $response = $this->post(
            route('admin.staff.store'),
            [
                'name' => 'Integration Coach',
                'email' => $email,
                'role' => 'coach',
            ]
        );

        $response->assertStatus(201);

        $user = User::query()
            ->where('email', $email)
            ->firstOrFail();

        $this->assertTrue(
            $this->membership($user)->is_active
        );

        $this->assertSame(
            ['coach'],
            $this->membership($user)
                ->assignedRoles()
                ->with('role')
                ->get()
                ->pluck('role.name')
                ->all()
        );

        $this->assertTrue($user->must_change_password);
    }

    public function test_permission_grant_updates_organization(): void
    {
        $this->patch(
            route('admin.staff.permissions.update', $this->coach),
            [
                'role' => 'coach',
                'permission' => 'payroll.view-all',
                'operation' => 'grant',
            ]
        )->assertRedirect();

        $this->assertContains(
            'payroll.view-all',
            app(OrganizationContext::class)->permissionsFor(
                $this->coach,
                $this->organization->id,
                'coach'
            )
        );
    }

    public function test_permission_revocation_updates_organization(): void
    {
        $url = route(
            'admin.staff.permissions.update',
            $this->coach
        );

        $this->patch($url, [
            'role' => 'coach',
            'permission' => 'payroll.view-all',
            'operation' => 'grant',
        ])->assertRedirect();

        $context = app(OrganizationContext::class);

        $this->assertContains(
            'payroll.view-all',
            $context->permissionsFor(
                $this->coach,
                $this->organization->id,
                'coach'
            )
        );

        $this->patch($url, [
            'role' => 'coach',
            'permission' => 'payroll.view-all',
            'operation' => 'revoke',
        ])->assertRedirect();

        $this->assertNotContains(
            'payroll.view-all',
            $context->permissionsFor(
                $this->coach,
                $this->organization->id,
                'coach'
            )
        );
    }

    public function test_account_deactivation_updates_membership(): void
    {
        $this->patch(
            route('admin.staff.status', $this->coach),
            [
                'active' => 0,
                'reason' => 'Integration test',
            ]
        )->assertRedirect()->assertSessionHasNoErrors();

        $this->assertFalse(
            $this->coach->fresh()->is_active
        );

        $this->assertFalse(
            $this->membership($this->coach)->is_active
        );

        $this->assertEmpty(
            app(OrganizationContext::class)
                ->availableOrganizations($this->coach)
        );
    }

    public function test_account_reactivation_updates_membership(): void
    {
        $url = route('admin.staff.status', $this->coach);

        $this->patch($url, [
            'active' => 0,
            'reason' => 'Integration test',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertFalse(
            $this->membership($this->coach)->is_active
        );

        $this->patch($url, [
            'active' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue(
            $this->coach->fresh()->is_active
        );

        $this->assertTrue(
            $this->membership($this->coach)->is_active
        );
    }

    public function test_failed_sync_rolls_back_permission_grant(): void
    {
        $permission = Permission::findByName(
            'payroll.view-all',
            'web'
        );

        $role = Role::findByName(
            'coach',
            'web'
        );

        $this->mock(
            OrganizationPermissionSyncService::class,
            function ($mock) {
                $mock->shouldReceive('sync')
                    ->once()
                    ->andThrow(
                        new \LogicException('Synchronization failed')
                    );
            }
        );

        $this->patch(
            route('admin.staff.permissions.update', $this->coach),
            [
                'role' => 'coach',
                'permission' => 'payroll.view-all',
                'operation' => 'grant',
            ]
        )->assertStatus(500);

        $this->assertDatabaseMissing(
            'user_role_permissions',
            [
                'user_id' => $this->coach->id,
                'role_id' => $role->id,
                'permission_id' => $permission->id,
            ]
        );
    }
}
