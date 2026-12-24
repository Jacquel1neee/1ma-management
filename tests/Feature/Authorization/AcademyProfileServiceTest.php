<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademyProfileService;
use App\Services\AuditLogService;
use App\Services\OrganizationContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AcademyProfileServiceTest extends TestCase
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

    private function profileService(): AcademyProfileService
    {
        return app(AcademyProfileService::class);
    }

    private function profileOwner(): User
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        return $owner;
    }

    private function updateProfile(
        User $owner,
        array $attributes,
        ?int $organizationId = null
    ): void {
        $this->profileService()->update(
            $owner,
            $organizationId ?? $this->academy->id,
            $attributes,
            app('request')
        );
    }

    public function test_owner_can_read_local_profile(): void
    {
        $owner = $this->profileOwner();

        $profile = $this->profileService()->profile(
            $owner,
            app('request')
        );

        $this->assertSame(
            $this->academy->id,
            $profile['id']
        );

        $this->assertSame(
            $this->academy->name,
            $profile['name']
        );

        $this->assertSame(
            $this->academy->student_code_prefix,
            $profile['student_code_prefix']
        );
    }

    public function test_owner_can_update_academy_profile(): void
    {
        $owner = $this->profileOwner();

        $this->updateProfile($owner, [
            'name' => 'Updated Academy',
            'locale' => 'zh',
        ]);

        $this->assertDatabaseHas('organizations', [
            'id' => $this->academy->id,
            'name' => 'Updated Academy',
            'locale' => 'zh',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'academy_profile',
            'action' => 'updated',
        ]);
    }

    public function test_update_preserves_other_academies(): void
    {
        $owner = $this->profileOwner();
        $external = $this->academy();

        $before = $external->fresh()->getAttributes();

        $this->updateProfile($owner, [
            'name' => 'Local Academy',
            'locale' => 'en',
        ]);

        $this->assertSame(
            $before,
            $external->fresh()->getAttributes()
        );
    }

    public function test_same_owner_cannot_update_stale_academy_context(): void
    {
        $owner = $this->profileOwner();
        $external = $this->academy();

        $this->assign($owner, $external, 'owner');

        $before = $external->name;

        try {
            $this->updateProfile(
                $owner,
                [
                    'name' => 'Unauthorized Update',
                    'locale' => 'en',
                ],
                $external->id
            );

            $this->fail('Stale context was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame(
            $before,
            $external->fresh()->name
        );
    }

    public function test_admin_cannot_update_without_delegation(): void
    {
        $admin = User::factory()->create();

        $this->assign($admin, $this->academy, 'admin');
        $this->context($admin, $this->academy, 'admin');

        $this->expectException(HttpException::class);

        $this->updateProfile($admin, [
            'name' => 'Unauthorized',
            'locale' => 'en',
        ]);
    }

    public function test_global_developer_cannot_read_profile(): void
    {
        $developer = User::factory()->create();

        $developer->assignRole('developer');

        $this->context($developer, $this->academy);

        $this->expectException(HttpException::class);

        $this->profileService()->profile(
            $developer,
            app('request')
        );
    }

    public function test_protected_fields_cannot_be_modified(): void
    {
        $owner = $this->profileOwner();

        foreach ([
            'student_code_prefix' => 'OTHER',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'slug' => 'changed',
            'is_active' => false,
            'logo_light' => 'unexpected.png',
            'organization_id' => 999,
        ] as $field => $value) {
            try {
                $this->updateProfile($owner, [
                    'name' => 'Unauthorized',
                    'locale' => 'en',
                    $field => $value,
                ]);

                $this->fail(
                    'Protected field accepted: '.$field
                );
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'profile',
                    $exception->errors()
                );
            }
        }

        $this->assertSame(
            $this->academy->getAttributes(),
            $this->academy->fresh()->getAttributes()
        );
    }

    public function test_invalid_name_and_locale_are_rejected(): void
    {
        $owner = $this->profileOwner();

        try {
            $this->updateProfile($owner, [
                'name' => '   ',
                'locale' => 'invalid',
            ]);

            $this->fail('Invalid profile was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'name',
                $exception->errors()
            );

            $this->assertArrayHasKey(
                'locale',
                $exception->errors()
            );
        }
    }

    public function test_unchanged_profile_does_not_duplicate_audit(): void
    {
        $owner = $this->profileOwner();

        $attributes = [
            'name' => 'New Academy Name',
            'locale' => 'en',
        ];

        $this->updateProfile($owner, $attributes);
        $this->updateProfile($owner, $attributes);

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('organization_id', $this->academy->id)
                ->where('module', 'academy_profile')
                ->where('action', 'updated')
                ->count()
        );
    }

    public function test_audit_failure_rolls_back_profile_update(): void
    {
        $owner = $this->profileOwner();

        $before = $this->academy->name;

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
            $this->updateProfile($owner, [
                'name' => 'Rollback Academy',
                'locale' => 'zh',
            ]);

            $this->fail('Audit failure was ignored.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Audit unavailable',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $before,
            $this->academy->fresh()->name
        );
    }

    public function test_disabled_authorization_denies_profile_access(): void
    {
        $owner = $this->profileOwner();

        config(['organization.authorization_enabled' => false]);

        $this->expectException(HttpException::class);

        $this->profileService()->profile(
            $owner,
            app('request')
        );
    }

    public function test_platform_context_denies_profile_access(): void
    {
        $owner = $this->profileOwner();

        app('request')->session()->put(
            config('platform.session_key'),
            ['user_id' => $owner->id]
        );

        $this->expectException(HttpException::class);

        $this->profileService()->profile(
            $owner,
            app('request')
        );
    }
}
