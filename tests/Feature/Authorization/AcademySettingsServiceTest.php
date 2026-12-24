<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationSetting;
use App\Models\OrganizationUserRole;
use App\Models\User;
use App\Services\AcademySettingsService;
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

class AcademySettingsServiceTest extends TestCase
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

    private function settingsOwner(): User
    {
        $owner = User::factory()->create();

        $this->assign($owner, $this->academy, 'owner');
        $this->context($owner, $this->academy);

        return $owner;
    }

    private function settingsService(): AcademySettingsService
    {
        return app(AcademySettingsService::class);
    }

    private function readSettings(User $owner): array
    {
        return $this->settingsService()->settings(
            $owner,
            app('request')
        );
    }

    private function updateSettings(
        User $owner,
        array $attributes,
        ?int $organizationId = null
    ): void {
        $this->settingsService()->update(
            $owner,
            $organizationId ?? $this->academy->id,
            $attributes,
            app('request')
        );
    }

    public function test_unconfigured_academy_has_neutral_defaults(): void
    {
        $owner = $this->settingsOwner();

        $settings = $this->readSettings($owner);

        $this->assertNull($settings['tagline']);
        $this->assertNull($settings['contact_email']);
        $this->assertSame('#334155', $settings['primary_color']);

        $this->assertDatabaseCount('organization_settings', 0);
    }

    public function test_owner_can_update_branding_and_contact(): void
    {
        $owner = $this->settingsOwner();

        $attributes = [
            'tagline' => 'Train Together',
            'primary_color' => '#DF2029',
            'secondary_color' => '#000000',
            'contact_email' => 'academy@example.com',
            'contact_phone' => '+60 12-345 6789',
            'whatsapp_number' => '+60123456789',
            'address' => 'Academy Address',
        ];

        $this->updateSettings($owner, $attributes);

        $attributes['primary_color'] = '#df2029';

        $this->assertSame(
            $attributes,
            $this->readSettings($owner)
        );

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->academy->id,
            'module' => 'academy_settings',
            'action' => 'updated',
        ]);
    }

    public function test_partial_update_preserves_existing_values(): void
    {
        $owner = $this->settingsOwner();

        $this->updateSettings($owner, [
            'tagline' => 'Original Tagline',
            'primary_color' => '#df2029',
        ]);

        $this->updateSettings($owner, [
            'contact_email' => 'academy@example.com',
        ]);

        $settings = $this->readSettings($owner);

        $this->assertSame('Original Tagline', $settings['tagline']);
        $this->assertSame('#df2029', $settings['primary_color']);
        $this->assertSame(
            'academy@example.com',
            $settings['contact_email']
        );

        $this->assertDatabaseCount('organization_settings', 1);
    }

    public function test_other_academy_settings_remain_isolated(): void
    {
        $owner = $this->settingsOwner();
        $external = $this->academy();

        $this->assign($owner, $external, 'owner');

        $this->context($owner, $external);

        $this->updateSettings(
            $owner,
            ['tagline' => 'External Academy'],
            $external->id
        );

        $this->context($owner, $this->academy);

        $this->assertNull(
            $this->readSettings($owner)['tagline']
        );

        $this->updateSettings($owner, [
            'tagline' => 'Local Academy',
        ]);

        $this->context($owner, $external);

        $this->assertSame(
            'External Academy',
            $this->readSettings($owner)['tagline']
        );

        $this->assertDatabaseCount('organization_settings', 2);
    }

    public function test_stale_organization_context_is_denied(): void
    {
        $owner = $this->settingsOwner();
        $external = $this->academy();

        $this->assign($owner, $external, 'owner');

        try {
            $this->updateSettings(
                $owner,
                ['tagline' => 'Wrong Academy'],
                $external->id
            );

            $this->fail('Stale organization context accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('organization_settings', 0);
    }

    public function test_admin_cannot_update_settings(): void
    {
        $admin = User::factory()->create();

        $this->assign($admin, $this->academy, 'admin');
        $this->context($admin, $this->academy, 'admin');

        try {
            $this->updateSettings($admin, [
                'tagline' => 'Unauthorized',
            ]);

            $this->fail('Admin updated protected settings.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('organization_settings', 0);
    }

    public function test_developer_cannot_read_settings(): void
    {
        $developer = User::factory()->create();
        $developer->assignRole('developer');

        $this->context($developer, $this->academy);

        try {
            $this->readSettings($developer);

            $this->fail('Developer accessed tenant settings.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_unknown_and_protected_fields_are_rejected(): void
    {
        $owner = $this->settingsOwner();

        foreach ([
            'organization_id',
            'currency',
            'student_code_prefix',
            'logo_light',
            'bank_account',
            'is_active',
        ] as $field) {
            try {
                $this->updateSettings($owner, [
                    $field => 'invalid',
                ]);

                $this->fail('Protected field accepted: '.$field);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'settings',
                    $exception->errors()
                );
            }
        }

        $this->assertDatabaseCount('organization_settings', 0);
    }

    public function test_invalid_settings_are_rejected(): void
    {
        $owner = $this->settingsOwner();

        try {
            $this->updateSettings($owner, [
                'primary_color' => 'red; display:none',
                'secondary_color' => '#12345',
                'contact_email' => 'invalid-email',
                'contact_phone' => 'invalid-phone',
                'whatsapp_number' => '0123456789',
                'tagline' => str_repeat('a', 151),
                'address' => str_repeat('a', 501),
            ]);

            $this->fail('Invalid settings were accepted.');
        } catch (ValidationException $exception) {
            foreach ([
                'primary_color',
                'secondary_color',
                'contact_email',
                'contact_phone',
                'whatsapp_number',
                'tagline',
                'address',
            ] as $field) {
                $this->assertArrayHasKey(
                    $field,
                    $exception->errors()
                );
            }
        }

        $this->assertDatabaseCount('organization_settings', 0);
    }

    public function test_contact_details_can_be_cleared(): void
    {
        $owner = $this->settingsOwner();

        $this->updateSettings($owner, [
            'contact_email' => 'academy@example.com',
        ]);

        $this->updateSettings($owner, [
            'contact_email' => null,
        ]);

        $this->assertNull(
            $this->readSettings($owner)['contact_email']
        );
    }

    public function test_unchanged_settings_do_not_duplicate_audit(): void
    {
        $owner = $this->settingsOwner();

        $attributes = [
            'tagline' => 'Academy Tagline',
        ];

        $this->updateSettings($owner, $attributes);
        $this->updateSettings($owner, $attributes);

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('organization_id', $this->academy->id)
                ->where('module', 'academy_settings')
                ->count()
        );
    }

    public function test_audit_failure_rolls_back_settings(): void
    {
        $owner = $this->settingsOwner();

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
            $this->updateSettings($owner, [
                'tagline' => 'Rollback Tagline',
            ]);

            $this->fail('Audit failure was ignored.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Audit unavailable',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('organization_settings', 0);
    }

    public function test_disabled_authorization_denies_settings(): void
    {
        $owner = $this->settingsOwner();

        config(['organization.authorization_enabled' => false]);

        $this->expectException(HttpException::class);

        $this->readSettings($owner);
    }

    public function test_platform_context_denies_settings(): void
    {
        $owner = $this->settingsOwner();

        app('request')->session()->put(
            config('platform.session_key'),
            ['user_id' => $owner->id]
        );

        $this->expectException(HttpException::class);

        $this->readSettings($owner);
    }

    public function test_unrelated_settings_are_preserved(): void
    {
        $owner = $this->settingsOwner();

        $unrelated = new OrganizationSetting;

        $unrelated->forceFill([
            'organization_id' => $this->academy->id,
            'key' => 'unrelated_test_setting',
            'value' => ['enabled' => true],
        ])->saveOrFail();

        $before = $unrelated->fresh()->getAttributes();

        $this->updateSettings($owner, [
            'tagline' => 'New Tagline',
        ]);

        $this->assertSame(
            $before,
            $unrelated->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('organization_settings', 2);
    }
}
