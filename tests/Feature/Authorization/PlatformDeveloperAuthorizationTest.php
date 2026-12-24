<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformDeveloperAuthorization;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformDeveloperAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function account(string $role): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole($role);

        return $user;
    }

    public function test_developer_has_technical_permissions(): void
    {
        $developer = $this->account('developer');
        $service = app(PlatformDeveloperAuthorization::class);

        $this->assertCount(8, $service->permissions($developer));

        foreach (config('platform.technical_permissions') as $permission) {
            $this->assertTrue($service->allows($developer, $permission));
        }
    }

    public function test_developer_has_no_business_permissions_in_platform_context(): void
    {
        $developer = $this->account('developer');
        $service = app(PlatformDeveloperAuthorization::class);

        foreach ([
            'students.view',
            'students.update',
            'payments.view',
            'payments.approve',
            'payroll.view-all',
            'payroll.manage-rates',
            'settings.manage',
            'staff.update',
            'permissions.assign',
            'audit.view',
        ] as $permission) {
            $this->assertFalse($service->allows($developer, $permission));
        }
    }

    public function test_academy_roles_do_not_inherit_platform_access(): void
    {
        $service = app(PlatformDeveloperAuthorization::class);

        foreach ([
            'owner', 'admin', 'coach',
            'parent', 'student', 'customer',
        ] as $role) {
            $user = $this->account($role);

            $this->assertFalse($service->eligible($user));
            $this->assertCount(0, $service->permissions($user));
        }
    }

    public function test_inactive_developer_is_denied(): void
    {
        $developer = $this->account('developer');

        $developer->forceFill(['is_active' => false])->save();

        $this->assertFalse(
            app(PlatformDeveloperAuthorization::class)
                ->eligible($developer)
        );
    }

    public function test_developer_requiring_password_change_is_denied(): void
    {
        $developer = $this->account('developer');

        $developer->forceFill([
            'must_change_password' => true,
        ])->save();

        $this->assertFalse(
            app(PlatformDeveloperAuthorization::class)
                ->eligible($developer)
        );
    }

    public function test_revoked_developer_role_is_denied(): void
    {
        $developer = $this->account('developer');

        $developer->removeRole('developer');

        $this->assertFalse(
            app(PlatformDeveloperAuthorization::class)
                ->eligible($developer)
        );
    }

    public function test_multiple_roles_do_not_expand_platform_permissions(): void
    {
        $developer = $this->account('developer');

        $developer->assignRole(['owner', 'admin', 'coach']);

        $service = app(PlatformDeveloperAuthorization::class);

        $this->assertCount(8, $service->permissions($developer));

        $this->assertFalse(
            $service->allows($developer, 'payments.view')
        );
    }

    public function test_monitoring_is_disabled_by_default(): void
    {
        $this->assertFalse(config('platform.monitoring_enabled'));
    }
}
