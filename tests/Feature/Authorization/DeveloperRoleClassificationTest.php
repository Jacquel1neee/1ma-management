<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperRoleClassificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_developer_is_not_an_academy_staff_role(): void
    {
        $this->assertSame(
            ['owner', 'admin', 'coach'],
            config('active-role.staff_roles')
        );

        $this->assertSame(
            ['owner', 'admin'],
            config('active-role.management_roles')
        );

        $this->assertArrayHasKey(
            'developer',
            config('active-role.roles')
        );
    }

    public function test_developer_only_account_is_not_business_staff(): void
    {
        $user = User::factory()->create();

        $user->assignRole('developer');

        $this->assertTrue($user->isDeveloper());
        $this->assertFalse($user->isStaff());
        $this->assertFalse($user->isManagement());
    }

    public function test_developer_with_coach_role_preserves_staff_classification(): void
    {
        $user = User::factory()->create();

        $user->assignRole('developer', 'coach');

        $this->assertTrue($user->isDeveloper());
        $this->assertTrue($user->isStaff());
        $this->assertFalse($user->isManagement());
    }

    public function test_developer_with_admin_role_preserves_management_classification(): void
    {
        $user = User::factory()->create();

        $user->assignRole('developer', 'admin');

        $this->assertTrue($user->isDeveloper());
        $this->assertTrue($user->isStaff());
        $this->assertTrue($user->isManagement());
    }

    public function test_owner_remains_business_management(): void
    {
        $user = User::factory()->create();

        $user->assignRole('owner');

        $this->assertFalse($user->isDeveloper());
        $this->assertTrue($user->isStaff());
        $this->assertTrue($user->isManagement());
    }

    public function test_member_is_not_business_staff(): void
    {
        $user = User::factory()->create();

        $user->assignRole('student');

        $this->assertFalse($user->isDeveloper());
        $this->assertFalse($user->isStaff());
        $this->assertFalse($user->isManagement());
    }
}
