<?php

namespace Tests\Feature\Management;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithActiveRoles;
use Tests\TestCase;

class StaffDirectoryTest extends TestCase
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

        return $user;
    }

    public function test_guest_cannot_access_staff_directory(): void
    {
        $this->get('/admin/staff')
            ->assertRedirect(route('login'));
    }

    public function test_management_roles_can_access_directory(): void
    {
        foreach (['owner', 'admin'] as $role) {
            $account = $this->account($role);
            $this->activateRole($account);
            $this
                ->get('/admin/staff')
                ->assertOk()
                ->assertViewIs('management.staff.index');
        }
    }

    public function test_default_coach_cannot_access_directory(): void
    {
        $this->actingAs($this->account('coach'))
            ->get('/admin/staff')
            ->assertForbidden();
    }

    public function test_coach_with_staff_view_permission_can_access_directory(): void
    {
        $coach = $this->account('coach');

        $this->grantRolePermissions($coach, 'staff.view');

        $this->actingAs($coach)
            ->get('/admin/staff')
            ->assertOk();
    }

    public function test_member_roles_cannot_access_directory(): void
    {
        foreach (['parent', 'student', 'customer'] as $role) {
            $account = $this->account($role);
            $this->activateRole($account);
            $this
                ->get('/admin/staff')
                ->assertForbidden();
        }
    }

    public function test_member_cannot_access_even_with_direct_permissions(): void
    {
        $parent = $this->account('parent');

        $parent->givePermissionTo([
            'dashboard.view',
            'staff.view',
        ]);

        $this->actingAs($parent)
            ->get('/admin/staff')
            ->assertForbidden();
    }

    public function test_inactive_admin_cannot_access_directory(): void
    {
        $admin = $this->account('admin', [
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_temporary_password_account_cannot_access_directory(): void
    {
        $admin = $this->account('admin', [
            'must_change_password' => true,
        ]);

        $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertRedirect(route('password.force.show'));
    }

    public function test_directory_only_contains_staff_accounts(): void
    {
        $admin = $this->account('admin');

        $coach = $this->account('coach');

        $this->account('parent');
        $this->account('student');
        $this->account('customer');

        User::factory()->create();

        $response = $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$admin->id, $coach->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );
    }

    public function test_developer_only_account_is_excluded_from_directory(): void
    {
        $admin = $this->account('admin');
        $developer = $this->account('developer');

        $response = $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk();

        $this->assertSame(
            [$admin->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );

        $this->assertSame(
            1,
            $response->viewData('statistics')['total']
        );

        $this->assertNotContains(
            'developer',
            $response->viewData('roles')
        );

        $this->assertTrue($developer->fresh()->isDeveloper());
    }

    public function test_developer_is_not_a_valid_directory_role_filter(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->getJson('/admin/staff?role=developer')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
    }

    public function test_developer_with_coach_role_remains_in_directory(): void
    {
        $admin = $this->account('admin');
        $developer = $this->account('developer');
        $developer->assignRole('coach');

        $response = $this->actingAs($admin)
            ->get('/admin/staff?role=coach')
            ->assertOk();

        $this->assertSame(
            [$developer->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );

        $this->assertTrue($developer->fresh()->isDeveloper());
        $this->assertTrue($developer->fresh()->hasRole('coach'));
    }

    public function test_staff_statistics_are_correct(): void
    {
        $admin = $this->account('admin');

        $coach = $this->account('coach');

        $this->grantRolePermissions($coach, 'payments.approve');

        $this->account('coach', [
            'is_active' => false,
        ]);

        $this->account('parent');

        $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk()
            ->assertViewHas('statistics', [
                'total' => 3,
                'active' => 2,
                'inactive' => 1,
                'custom_access' => 1,
            ]);
    }

    public function test_search_by_name(): void
    {
        $admin = $this->account('admin', [
            'name' => 'Management Account',
        ]);

        $coach = $this->account('coach', [
            'name' => 'Unique Coach Alpha',
        ]);

        $this->account('coach', [
            'name' => 'Another Instructor',
        ]);

        $response = $this->actingAs($admin)
            ->get('/admin/staff?search=Unique+Coach+Alpha')
            ->assertOk();

        $this->assertSame(
            [$coach->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );
    }

    public function test_search_by_email(): void
    {
        $admin = $this->account('admin');

        $coach = $this->account('coach', [
            'email' => 'unique-coach@example.test',
        ]);

        $response = $this->actingAs($admin)
            ->get('/admin/staff?search=unique-coach')
            ->assertOk();

        $this->assertSame(
            [$coach->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );
    }

    public function test_role_filter_supports_multiple_role_accounts(): void
    {
        $admin = $this->account('admin');

        $developer = $this->account('developer');

        $developer->assignRole('coach');

        $coach = $this->account('coach');

        $response = $this->actingAs($admin)
            ->get('/admin/staff?role=coach')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$developer->id, $coach->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );
    }

    public function test_account_status_filter(): void
    {
        $admin = $this->account('admin');

        $active = $this->account('coach');

        $inactive = $this->account('coach', [
            'is_active' => false,
        ]);

        $response = $this->actingAs($admin)
            ->get('/admin/staff?status=inactive')
            ->assertOk();

        $this->assertSame(
            [$inactive->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );

        $response = $this->get('/admin/staff?status=active')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$admin->id, $active->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );
    }

    public function test_search_role_and_status_filters_can_be_combined(): void
    {
        $admin = $this->account('admin');

        $target = $this->account('coach', [
            'name' => 'Alpha Coach',
        ]);

        $this->account('coach', [
            'name' => 'Alpha Inactive',
            'is_active' => false,
        ]);

        $this->account('admin', [
            'name' => 'Alpha Admin',
        ]);

        $response = $this->actingAs($admin)
            ->get('/admin/staff?search=Alpha&role=coach&status=active')
            ->assertOk();

        $this->assertSame(
            [$target->id],
            $response->viewData('staff')
                ->getCollection()
                ->pluck('id')
                ->all()
        );
    }

    public function test_empty_search_results_are_handled(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->get('/admin/staff?search=nonexistent-account-12345')
            ->assertOk()
            ->assertSee('No matching staff accounts');
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->getJson('/admin/staff?role=unknown&status=unknown')
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'role',
                'status',
            ]);
    }

    public function test_oversized_search_is_rejected(): void
    {
        $admin = $this->account('admin');

        $this->actingAs($admin)
            ->getJson('/admin/staff?search='.str_repeat('a', 101))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');
    }

    public function test_directory_is_paginated(): void
    {
        $admin = $this->account('admin');

        for ($i = 1; $i <= 17; $i++) {
            $this->account('coach', [
                'name' => sprintf('Pagination Coach %02d', $i),
            ]);
        }

        $response = $this->actingAs($admin)
            ->get('/admin/staff?role=coach&status=active')
            ->assertOk();

        $staff = $response->viewData('staff');

        $this->assertSame(15, $staff->count());
        $this->assertSame(17, $staff->total());
        $this->assertSame(2, $staff->lastPage());

        parse_str(
            parse_url($staff->nextPageUrl(), PHP_URL_QUERY),
            $parameters
        );

        $this->assertSame('coach', $parameters['role']);
        $this->assertSame('active', $parameters['status']);
        $this->assertSame('2', $parameters['page']);

        $response = $this->get(
            '/admin/staff?role=coach&status=active&page=2'
        )->assertOk();

        $this->assertSame(
            2,
            $response->viewData('staff')->count()
        );
    }

    public function test_sensitive_account_fields_are_not_loaded(): void
    {
        $admin = $this->account('admin');

        $this->account('coach', [
            'remember_token' => 'private-test-token',
        ]);

        $response = $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk()
            ->assertDontSee('private-test-token');

        foreach (
            $response->viewData('staff')->getCollection() as $member
        ) {
            foreach ([
                'password',
                'remember_token',
                'two_factor_secret',
                'two_factor_recovery_codes',
                'deactivation_reason',
            ] as $field) {
                $this->assertArrayNotHasKey(
                    $field,
                    $member->getAttributes()
                );
            }

            $this->assertFalse(
                $member->relationLoaded('permissions')
            );
        }
    }

    public function test_directory_response_is_not_cacheable(): void
    {
        $admin = $this->account('admin');

        $response = $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk();

        $cacheControl = $response->headers->get('Cache-Control');

        $this->assertStringContainsString(
            'no-store',
            $cacheControl
        );

        $this->assertStringContainsString(
            'private',
            $cacheControl
        );
    }

    public function test_staff_names_are_html_escaped(): void
    {
        $admin = $this->account('admin');

        $name = '<script>alert("test")</script>';

        $this->account('coach', [
            'name' => $name,
        ]);

        $this->actingAs($admin)
            ->get('/admin/staff')
            ->assertOk()
            ->assertSee($name)
            ->assertDontSee($name, false);
    }

    public function test_guest_cannot_create_staff(): void
    {
        $this->postJson('/admin/staff', [
            'name' => 'Unauthorized Coach',
            'email' => 'unauthorized@example.test',
            'role' => 'coach',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('users', 0);
    }
}
