<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformDeveloperAuthorization;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeveloperPermissionCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_developer_role_has_no_default_business_permissions(): void
    {
        $developer = Role::findByName('developer', 'web');

        $this->assertCount(0, $developer->permissions);
    }

    public function test_owner_and_admin_keep_business_permissions(): void
    {
        foreach (['owner', 'admin'] as $name) {
            $role = Role::findByName($name, 'web');

            $this->assertTrue(
                $role->hasPermissionTo('students.view')
            );

            $this->assertTrue(
                $role->hasPermissionTo('payments.approve')
            );

            $this->assertTrue(
                $role->hasPermissionTo('payroll.view-all')
            );
        }
    }

    public function test_reseeding_does_not_restore_developer_business_permissions(): void
    {
        $developer = Role::findByName('developer', 'web');

        $developer->givePermissionTo('students.view');

        $this->seed(RolePermissionSeeder::class);

        $this->assertCount(
            0,
            $developer->fresh()->permissions
        );
    }

    public function test_technical_permissions_remain_independent(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole('developer');

        $service = app(PlatformDeveloperAuthorization::class);

        $this->assertCount(8, $service->permissions($user));

        $this->assertTrue(
            $service->allows($user, 'platform.health.view')
        );

        $this->assertFalse(
            $service->allows($user, 'students.view')
        );
    }

    public function test_cleanup_preserves_other_roles_and_accounts(): void
    {
        $developer = Role::findByName('developer', 'web');

        $developer->givePermissionTo([
            'students.view',
            'payments.approve',
        ]);

        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $user->assignRole(['developer', 'coach']);

        $before = DB::table('role_has_permissions')
            ->where('role_id', '!=', $developer->id)
            ->orderBy('role_id')
            ->orderBy('permission_id')
            ->get()
            ->toJson();

        $migration = require database_path(
            'migrations/2026_12_24_150000_remove_developer_business_permissions.php'
        );

        $migration->up();

        $this->assertCount(
            0,
            $developer->fresh()->permissions
        );

        $this->assertTrue(
            $user->fresh()->hasRole('developer')
        );

        $this->assertTrue(
            $user->fresh()->hasRole('coach')
        );

        $after = DB::table('role_has_permissions')
            ->where('role_id', '!=', $developer->id)
            ->orderBy('role_id')
            ->orderBy('permission_id')
            ->get()
            ->toJson();

        $this->assertSame($before, $after);
    }
}
