<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OrganizationPermissionSyncService;
use App\Services\OrganizationStaffCreationService;
use App\Services\StaffCreationService;
use App\Services\StaffManagementService;
use App\Services\StaffPasswordService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use LogicException;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationStaffCreationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    private User $admin;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
        ]);

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $singleOrganization = $this->name() ===
            'test_legacy_sync_is_locked_even_with_one_organization';

        if (! $singleOrganization) {
            $this->external = new Organization;

            $this->external->forceFill([
                'name' => 'External Academy',
                'slug' => 'external-academy',
                'student_code_prefix' => 'EXT',
                'is_active' => true,
            ])->saveOrFail();
        }

        $this->admin = User::factory()->create();
        $this->coach = User::factory()->create();

        $this->assign($this->admin, $this->local, 'admin');
        $this->assign($this->coach, $this->local, 'coach');
        if (! $singleOrganization) {
            $this->assign($this->coach, $this->external, 'coach');
        }

        Route::middleware(['web', 'auth'])
            ->post('/_test/organization-staff-create',
                function (Request $request) {
                    $result = app(
                        OrganizationStaffCreationService::class
                    )->create(
                        $request->user(),
                        $request->all(),
                        $request
                    );

                    return response()->json([
                        'id' => $result['user']->id,
                        'temporary_password' => $result['temporary_password'],
                    ], 201);
                }
            );

        Route::middleware(['web', 'auth'])
            ->post('/_test/legacy-staff-create',
                function (Request $request) {
                    app(StaffCreationService::class)->create(
                        $request->user(),
                        $request->all(),
                        $request
                    );

                    return response()->noContent();
                }
            );

        Route::middleware(['web', 'auth'])
            ->patch('/_test/global-account/{target}/{operation}',
                function (
                    Request $request,
                    int $target,
                    string $operation
                ) {
                    $user = User::findOrFail($target);
                    $actor = $request->user();

                    match ($operation) {
                        'name' => app(
                            StaffManagementService::class
                        )->updateName(
                            $actor, $user, 'Changed', $request
                        ),
                        'status' => app(
                            StaffManagementService::class
                        )->changeStatus(
                            $actor, $user, false, 'Test', $request
                        ),
                        'password' => app(
                            StaffPasswordService::class
                        )->reset(
                            $actor, $user, 'password', $request
                        ),
                        default => abort(404),
                    };

                    return response()->noContent();
                }
            );

        $this->select($this->admin, 'admin');
    }

    private function assign(
        User $user,
        Organization $organization,
        string $role
    ): OrganizationMembership {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership) {
            $membership = new OrganizationMembership;

            $membership->forceFill([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'is_active' => true,
            ])->saveOrFail();
        }

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $membership;
    }

    private function select(User $user, string $role): void
    {
        $this->actingAs($user)->withSession([
            config('organization.session_key') => [
                'user_id' => $user->id,
                'organization_id' => $this->local->id,
            ],
            config('active-role.session_key') => [
                'user_id' => $user->id,
                'role' => $role,
            ],
        ]);
    }

    private function membership(
        User $user,
        Organization $organization
    ): OrganizationMembership {
        return OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }

    private function data(array $overrides = []): array
    {
        return array_replace([
            'name' => 'New Coach',
            'email' => 'new-coach@example.test',
            'role' => 'coach',
        ], $overrides);
    }

    private function createStaff(array $overrides = [])
    {
        return $this->postJson(
            '/_test/organization-staff-create',
            $this->data($overrides)
        );
    }

    public function test_new_coach_belongs_only_to_local_organization(): void
    {
        $response = $this->createStaff()->assertCreated();

        $user = User::findOrFail($response->json('id'));

        $membership = $this->membership($user, $this->local);

        $this->assertTrue($membership->is_active);

        $this->assertSame(
            ['coach'],
            $membership->assignedRoles()
                ->with('role')->get()->pluck('role.name')->all()
        );

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $this->external->id,
            'user_id' => $user->id,
        ]);

        $this->assertCount(0, $user->roles);
    }

    public function test_admin_can_create_local_admin(): void
    {
        $response = $this->createStaff([
            'role' => 'admin',
        ])->assertCreated();

        $user = User::findOrFail($response->json('id'));

        $this->assertSame(
            ['admin'],
            $this->membership($user, $this->local)
                ->assignedRoles()->with('role')
                ->get()->pluck('role.name')->all()
        );
    }

    public function test_temporary_password_is_hashed(): void
    {
        $response = $this->createStaff()->assertCreated();

        $user = User::findOrFail($response->json('id'));
        $password = $response->json('temporary_password');

        $this->assertTrue($user->must_change_password);
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertNotSame($password, $user->password);
    }

    public function test_duplicate_email_does_not_modify_existing_account(): void
    {
        $before = $this->coach->fresh();

        $this->createStaff([
            'email' => strtoupper($before->email),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $after = $this->coach->fresh();

        $this->assertSame($before->password, $after->password);
        $this->assertSame($before->name, $after->name);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_external_account_is_not_automatically_linked(): void
    {
        $user = User::factory()->create();

        $this->assign($user, $this->external, 'coach');

        $this->createStaff([
            'email' => $user->email,
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $this->local->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_default_coach_cannot_create_staff(): void
    {
        $this->select($this->coach, 'coach');

        $this->createStaff()->assertForbidden();
    }

    public function test_protected_roles_cannot_be_created(): void
    {
        foreach (['owner', 'developer'] as $role) {
            $this->createStaff([
                'role' => $role,
            ])->assertUnprocessable();
        }

        $this->assertDatabaseCount('users', 2);
    }

    public function test_untrusted_organization_and_account_fields_are_ignored(): void
    {
        $response = $this->createStaff([
            'organization_id' => $this->external->id,
            'created_by' => 999,
            'is_active' => false,
            'must_change_password' => false,
            'password' => 'UntrustedPassword123!',
        ])->assertCreated();

        $user = User::findOrFail($response->json('id'));

        $this->assertSame($this->admin->id, $user->created_by);
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->must_change_password);

        $this->assertFalse(
            Hash::check('UntrustedPassword123!', $user->password)
        );

        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $this->external->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_creation_audit_is_scoped_and_contains_no_password(): void
    {
        $response = $this->createStaff()->assertCreated();

        $audit = AuditLog::query()
            ->where('module', 'staff')
            ->where('action', 'created')
            ->sole();

        $this->assertEquals(
            $this->local->id, $audit->organization_id
        );

        $this->assertSame(['coach'], $audit->new_values['roles']);

        $this->assertStringNotContainsString(
            $response->json('temporary_password'),
            $audit->toJson()
        );

        $this->assertStringNotContainsString(
            User::findOrFail($response->json('id'))->password,
            $audit->toJson()
        );
    }

    public function test_audit_failure_rolls_back_all_creation_records(): void
    {
        $memberships = OrganizationMembership::count();
        $roles = OrganizationUserRole::count();

        $this->mock(AuditLogService::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(new RuntimeException('Audit failure'));

        $this->createStaff()->assertStatus(500);

        $this->assertDatabaseCount('users', 2);
        $this->assertSame($memberships, OrganizationMembership::count());
        $this->assertSame($roles, OrganizationUserRole::count());
    }

    public function test_legacy_creation_is_locked(): void
    {
        $this->postJson(
            '/_test/legacy-staff-create',
            $this->data()
        )->assertForbidden();

        $this->assertDatabaseCount('users', 2);
    }

    public function test_global_account_name_is_protected(): void
    {
        $name = $this->coach->name;

        $this->patchJson(
            '/_test/global-account/'.$this->coach->id.'/name'
        )->assertForbidden();

        $this->assertSame($name, $this->coach->fresh()->name);
    }

    public function test_global_account_status_is_protected(): void
    {
        $this->patchJson(
            '/_test/global-account/'.$this->coach->id.'/status'
        )->assertForbidden();

        $this->assertTrue($this->coach->fresh()->is_active);

        $this->assertTrue(
            $this->membership(
                $this->coach, $this->external
            )->is_active
        );
    }

    public function test_global_password_reset_is_protected(): void
    {
        $before = $this->coach->fresh();

        $this->patchJson(
            '/_test/global-account/'.$this->coach->id.'/password'
        )->assertForbidden();

        $this->assertSame(
            $before->password, $this->coach->fresh()->password
        );

        $this->assertSame(
            $before->remember_token,
            $this->coach->fresh()->remember_token
        );
    }

    public function test_legacy_sync_is_locked_even_with_one_organization(): void
    {
        $this->assertSame(1, Organization::query()->count());
        $this->assertSame(
            $this->local->getKey(),
            Organization::query()->sole()->getKey()
        );

        $this->assertTrue(
            config('organization.authorization_enabled')
        );

        $this->assertFalse(
            config('organization.switching_enabled')
        );

        $this->expectException(LogicException::class);

        DB::transaction(function () {
            app(OrganizationPermissionSyncService::class)
                ->sync($this->coach);
        });
    }

    public function test_legacy_owner_bootstrap_is_locked(): void
    {
        $this->artisan('1ma:bootstrap-owner')
            ->expectsOutput('Legacy owner bootstrap is disabled.')
            ->assertExitCode(1);
    }

    public function test_forged_organization_context_is_denied(): void
    {
        $this->withSession([
            config('organization.session_key') => [
                'user_id' => $this->admin->id,
                'organization_id' => $this->external->id,
            ],
        ]);

        $this->createStaff()->assertForbidden();
    }

    public function test_creation_is_disabled_before_cutover(): void
    {
        config(['organization.authorization_enabled' => false]);

        $this->createStaff()->assertForbidden();

        $this->assertDatabaseCount('users', 2);
    }
}
