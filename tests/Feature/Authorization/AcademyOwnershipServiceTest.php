<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademyOwnershipLifecycleService;
use App\Services\AcademyOwnershipService;
use App\Services\AuditLogService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AcademyOwnershipServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $academy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => true,
            'organization.staff_routes_enabled' => false,
            'platform.monitoring_enabled' => false,
        ]);

        $this->academy = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();
    }

    private function academy(): Organization
    {
        $organization = new Organization;

        $organization->forceFill([
            'name' => 'Test Academy',
            'slug' => 'academy-'.Str::lower(Str::random(12)),
            'student_code_prefix' => 'T'.Str::upper(Str::random(8)),
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
            'is_active' => true,
        ])->saveOrFail();

        return $organization;
    }

    private function assign(
        User $user,
        Organization $organization,
        string $role,
        bool $active = true
    ): OrganizationMembership {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->first() ?? new OrganizationMembership;

        $membership->forceFill([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'is_active' => $active,
        ])->saveOrFail();

        $assignment = new OrganizationUserRole;

        $assignment->forceFill([
            'membership_id' => $membership->id,
            'role_id' => Role::findByName($role, 'web')->id,
        ])->saveOrFail();

        return $membership;
    }

    private function context(
        User $user,
        Organization $organization,
        string $role = 'owner'
    ): void {
        $this->actingAs($user);

        $session = app('session.store');
        $session->flush();

        $session->put(OrganizationContext::SESSION_KEY, [
            'user_id' => $user->id,
            'organization_id' => $organization->id,
        ]);

        $session->put(config('active-role.session_key'), [
            'user_id' => $user->id,
            'role' => $role,
        ]);

        $request = Request::create('/ownership-test', 'GET');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set(
            'organization_id',
            $organization->id
        );

        app()->instance('request', $request);
    }

    private function service(): AcademyOwnershipService
    {
        return app(AcademyOwnershipService::class);
    }

    public function test_local_owner_can_manage_ownership(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        $this->assertTrue(
            $this->service()->canManageOwnership($owner)
        );
    }

    public function test_multiple_local_owners_are_supported(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->assign($first, $this->academy, 'owner');
        $this->assign($second, $this->academy, 'owner');
        $this->context($first, $this->academy);

        $this->assertSame(
            2,
            $this->service()->activeOwnerCount($first)
        );

        $this->assertFalse(
            $this->service()->isLastActiveOwner($first, $first)
        );
    }

    public function test_external_owners_are_not_exposed(): void
    {
        $owner = User::factory()->create();
        $external = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->assign($external, $this->academy(), 'owner');

        $this->context($owner, $this->academy);

        $this->assertSame(
            [$owner->id],
            $this->service()->owners($owner)
                ->pluck('user_id')->all()
        );

        $this->assertTrue(
            $this->service()->isLastActiveOwner($owner, $owner)
        );
    }

    public function test_same_owner_can_own_two_academies(): void
    {
        $owner = User::factory()->create();
        $secondOwner = User::factory()->create();
        $secondAcademy = $this->academy();

        $this->assign($owner, $this->academy, 'owner');
        $this->assign($owner, $secondAcademy, 'owner');
        $this->assign($secondOwner, $secondAcademy, 'owner');

        $this->context($owner, $this->academy);

        $this->assertSame(
            1,
            $this->service()->activeOwnerCount($owner)
        );

        $this->context($owner, $secondAcademy);

        $this->assertSame(
            2,
            $this->service()->activeOwnerCount($owner)
        );
    }

    public function test_inactive_owners_do_not_count(): void
    {
        $owner = User::factory()->create();
        $inactiveMember = User::factory()->create();
        $inactiveAccount = User::factory()->create([
            'is_active' => false,
        ]);

        $this->assign($owner, $this->academy, 'owner');

        $this->assign(
            $inactiveMember,
            $this->academy,
            'owner',
            false
        );

        $this->assign(
            $inactiveAccount,
            $this->academy,
            'owner'
        );

        $this->context($owner, $this->academy);

        $this->assertSame(
            1,
            $this->service()->activeOwnerCount($owner)
        );

        $this->assertTrue(
            $this->service()->isLastActiveOwner($owner, $owner)
        );
    }

    public function test_admin_cannot_manage_ownership(): void
    {
        $admin = User::factory()->create();

        $this->assign($admin, $this->academy, 'admin');
        $this->context($admin, $this->academy, 'admin');

        $this->assertFalse(
            $this->service()->canManageOwnership($admin)
        );
    }

    public function test_global_developer_cannot_manage_ownership(): void
    {
        $developer = User::factory()->create();
        $developer->assignRole('developer');

        $this->context($developer, $this->academy);

        $this->assertFalse(
            $this->service()->canManageOwnership($developer)
        );
    }

    public function test_owner_using_coach_role_is_denied(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->assign($owner, $this->academy, 'coach');

        $this->context($owner, $this->academy, 'coach');

        $this->assertFalse(
            $this->service()->canManageOwnership($owner)
        );
    }

    public function test_forged_owner_role_is_denied(): void
    {
        $admin = User::factory()->create();

        $this->assign($admin, $this->academy, 'admin');
        $this->context($admin, $this->academy, 'owner');

        $this->assertFalse(
            $this->service()->canManageOwnership($admin)
        );
    }

    public function test_platform_context_is_denied(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        app('request')->session()->put(
            config('platform.session_key'),
            ['user_id' => $owner->id]
        );

        $this->assertFalse(
            $this->service()->canManageOwnership($owner)
        );
    }

    public function test_disabled_authorization_denies_access(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        config(['organization.authorization_enabled' => false]);

        $this->assertFalse(
            $this->service()->canManageOwnership($owner)
        );
    }

    public function test_unauthorized_owner_list_returns_forbidden(): void
    {
        $admin = User::factory()->create();

        $this->assign($admin, $this->academy, 'admin');
        $this->context($admin, $this->academy, 'admin');

        try {
            $this->service()->owners($admin);

            $this->fail('Unauthorized access was allowed.');
        } catch (HttpException $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_owner_list_excludes_sensitive_fields(): void
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        $record = $this->service()->owners($owner)->first();

        foreach ([
            'password',
            'remember_token',
            'email',
            'two_factor_secret',
            'two_factor_recovery_codes',
            'last_login_at',
        ] as $field) {
            $this->assertArrayNotHasKey($field, $record);
        }
    }

    private function relinquish(
        User $owner,
        ?int $organizationId = null,
        string $password = 'ownership-password'
    ): void {
        app(AcademyOwnershipLifecycleService::class)
            ->relinquish(
                $owner,
                $organizationId ?? $this->academy->id,
                $password,
                app('request')
            );
    }

    private function lifecycleOwner(): User
    {
        $owner = User::factory()->create([
            'password' => Hash::make('ownership-password'),
        ]);

        $this->assign($owner, $this->academy, 'owner');

        return $owner;
    }

    private function hasOwnership(
        User $user,
        Organization $organization
    ): bool {
        return OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->whereHas('assignedRoles.role', fn ($query) => $query
                ->where('name', 'owner')
                ->where('guard_name', 'web'))
            ->exists();
    }

    public function test_owner_can_relinquish_when_another_owner_exists(): void
    {
        $owner = $this->lifecycleOwner();
        $other = $this->lifecycleOwner();

        $this->context($owner, $this->academy);

        $this->relinquish($owner);

        $this->assertFalse(
            $this->hasOwnership($owner, $this->academy)
        );

        $this->assertTrue(
            $this->hasOwnership($other, $this->academy)
        );

        $this->assertTrue($owner->fresh()->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'ownership',
            'action' => 'owner_relinquished',
        ]);

        $this->assertFalse(
            app('request')->session()->exists(
                config('active-role.session_key')
            )
        );
    }

    public function test_last_owner_cannot_relinquish(): void
    {
        $owner = $this->lifecycleOwner();

        $this->context($owner, $this->academy);

        try {
            $this->relinquish($owner);
            $this->fail('Last Owner was allowed to leave.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertTrue(
            $this->hasOwnership($owner, $this->academy)
        );

        $this->assertDatabaseMissing('audit_logs', [
            'module' => 'ownership',
            'action' => 'owner_relinquished',
        ]);
    }

    public function test_relinquishment_preserves_other_academy_ownership(): void
    {
        $owner = $this->lifecycleOwner();
        $this->lifecycleOwner();

        $external = $this->academy();

        $this->assign($owner, $external, 'owner');

        $this->context($owner, $this->academy);

        $this->relinquish($owner);

        $this->assertFalse(
            $this->hasOwnership($owner, $this->academy)
        );

        $this->assertTrue(
            $this->hasOwnership($owner, $external)
        );
    }

    public function test_relinquishment_preserves_coach_role(): void
    {
        $owner = $this->lifecycleOwner();
        $this->lifecycleOwner();

        $membership = $this->assign(
            $owner,
            $this->academy,
            'coach'
        );

        $this->context($owner, $this->academy);

        $this->relinquish($owner);

        $this->assertDatabaseHas('organization_user_roles', [
            'membership_id' => $membership->id,
            'role_id' => Role::findByName('coach', 'web')->id,
        ]);

        $this->assertTrue($membership->fresh()->is_active);
    }

    public function test_wrong_password_prevents_relinquishment(): void
    {
        $owner = $this->lifecycleOwner();
        $this->lifecycleOwner();

        $this->context($owner, $this->academy);

        try {
            $this->relinquish(
                $owner,
                password: 'wrong-password'
            );

            $this->fail('Wrong password was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'password',
                $exception->errors()
            );
        }

        $this->assertTrue(
            $this->hasOwnership($owner, $this->academy)
        );
    }

    public function test_stale_organization_context_prevents_relinquishment(): void
    {
        $owner = $this->lifecycleOwner();
        $this->lifecycleOwner();

        $external = $this->academy();

        $this->assign($owner, $external, 'owner');

        $this->context($owner, $this->academy);

        try {
            $this->relinquish($owner, $external->id);
            $this->fail('Stale organization was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertTrue(
            $this->hasOwnership($owner, $this->academy)
        );

        $this->assertTrue(
            $this->hasOwnership($owner, $external)
        );
    }

    public function test_inactive_second_owner_does_not_allow_relinquishment(): void
    {
        $owner = $this->lifecycleOwner();
        $other = $this->lifecycleOwner();

        $other->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->context($owner, $this->academy);

        try {
            $this->relinquish($owner);
            $this->fail('Inactive Owner was counted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertTrue(
            $this->hasOwnership($owner, $this->academy)
        );
    }

    public function test_audit_failure_rolls_back_relinquishment(): void
    {
        $owner = $this->lifecycleOwner();
        $this->lifecycleOwner();

        $this->context($owner, $this->academy);

        $this->mock(
            AuditLogService::class,
            function ($mock) {
                $mock->shouldReceive('record')
                    ->once()
                    ->andThrow(
                        new \RuntimeException('Audit unavailable')
                    );
            }
        );

        try {
            $this->relinquish($owner);
            $this->fail('Audit failure was ignored.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Audit unavailable',
                $exception->getMessage()
            );
        }

        $this->assertTrue(
            $this->hasOwnership($owner, $this->academy)
        );
    }
}
