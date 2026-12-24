<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeveloperTenantCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_preserves_non_developer_roles(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();

        $user->assignRole(['developer', 'admin', 'coach']);

        $organization = DB::table('organizations')
            ->where('slug', config('organization.default_slug'))
            ->first();

        $membershipId = DB::table('organization_memberships')
            ->insertGetId([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $assignments = [];

        foreach (['developer', 'admin', 'coach'] as $name) {
            $role = Role::findByName($name, 'web');

            $assignments[$name] = DB::table('organization_user_roles')
                ->insertGetId([
                    'membership_id' => $membershipId,
                    'role_id' => $role->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        $migration = require database_path(
            'migrations/2026_12_24_155000_remove_developer_tenant_assignments.php'
        );

        $migration->up();
        $migration->up();

        $this->assertDatabaseMissing('organization_user_roles', [
            'id' => $assignments['developer'],
        ]);

        foreach (['admin', 'coach'] as $name) {
            $this->assertDatabaseHas('organization_user_roles', [
                'id' => $assignments[$name],
                'membership_id' => $membershipId,
            ]);
        }

        $this->assertDatabaseHas('organization_memberships', [
            'id' => $membershipId,
            'user_id' => $user->id,
        ]);

        $this->assertTrue(
            $user->fresh()->hasRole('developer')
        );

        $this->assertTrue(
            $user->fresh()->hasAllRoles(['admin', 'coach'])
        );
    }
}
