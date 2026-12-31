<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\PlatformAcademyPreflight;
use App\Services\PlatformContext;
use App\Services\PlatformDeveloperAuthorization;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PlatformAcademyPreflightTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function service(): PlatformAcademyPreflight
    {
        return app(PlatformAcademyPreflight::class);
    }

    private function payload(): array
    {
        return [
            'name' => 'Example Martial Arts Academy',
            'slug' => 'example-martial-arts',
            'student_code_prefix' => 'XMA99',
            'owner_email' => 'owner@example.test',
        ];
    }

    private function fixture(): array
    {
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => Hash::make('PlatformTest123!'),
        ]);

        $user->assignRole('developer');

        config([
            'platform.monitoring_enabled' => true,
            'provisioning.enabled' => true,
            'provisioning.authorized_user_ids' => [
                (int) $user->id,
            ],
        ]);

        $session = new Store(
            'platform-provisioning-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        app(PlatformContext::class)->enter(
            $user,
            $session,
            'PlatformTest123!'
        );

        $request = app('request');

        $request->setLaravelSession($session);

        $request->setUserResolver(
            fn () => $user
        );

        $request->attributes->set('platform_active', true);

        return [$user, $request];
    }

    private function denied(
        Request $request,
        int $expected = 403
    ): void {
        try {
            $this->service()->check(
                $request,
                $this->payload()
            );

            $this->fail('Expected authorization denial.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(
                $expected,
                $e->getStatusCode()
            );
        }
    }

    private function invalid(array $changes, string $field): void
    {
        [, $request] = $this->fixture();

        try {
            $this->service()->check(
                $request,
                array_replace($this->payload(), $changes)
            );

            $this->fail('Expected validation failure.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey(
                $field,
                $e->errors()
            );
        }
    }

    public function test_provisioning_disabled_by_default(): void
    {
        $this->assertFalse(
            config('provisioning.enabled')
        );

        $this->assertSame(
            [],
            config('provisioning.authorized_user_ids')
        );
    }

    public function test_authorized_developer_can_preview(): void
    {
        [, $request] = $this->fixture();

        $result = $this->service()->check(
            $request,
            $this->payload()
        );

        $this->assertSame('MYR', $result['currency']);

        $this->assertSame(
            'Asia/Kuala_Lumpur',
            $result['timezone']
        );

        $this->assertSame(
            'XMA99',
            $result['student_code_prefix']
        );

        $this->assertSame(
            'example-martial-arts',
            $result['slug']
        );
    }

    public function test_monitoring_permission_does_not_grant_provisioning(): void
    {
        [$user, $request] = $this->fixture();

        config(['provisioning.authorized_user_ids' => []]);

        $this->assertTrue(
            app(PlatformDeveloperAuthorization::class)
                ->eligible($user)
        );

        $this->denied($request);
    }

    public function test_feature_lock(): void
    {
        [, $request] = $this->fixture();

        config(['provisioning.enabled' => false]);

        $this->denied($request, 404);
    }

    public function test_missing_platform_context_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $request->session()->forget(
            config('platform.session_key')
        );

        $this->denied($request);
    }

    public function test_missing_platform_attribute_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $request->attributes->set('platform_active', false);

        $this->denied($request);
    }

    public function test_inactive_developer_is_rejected(): void
    {
        [$user, $request] = $this->fixture();

        DB::table('users')
            ->where('id', $user->id)
            ->update(['is_active' => false]);

        $this->denied($request);
    }

    public function test_revoked_developer_is_rejected(): void
    {
        [$user, $request] = $this->fixture();

        $user->removeRole('developer');

        $this->denied($request);
    }

    public function test_password_change_required_is_rejected(): void
    {
        [$user, $request] = $this->fixture();

        DB::table('users')
            ->where('id', $user->id)
            ->update(['must_change_password' => true]);

        $this->denied($request);
    }

    public function test_academy_context_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $request->session()->put(
            config('organization.session_key'),
            ['organization_id' => 1]
        );

        $this->denied($request);
    }

    public function test_business_role_context_is_rejected(): void
    {
        [, $request] = $this->fixture();

        $request->session()->put(
            config('active-role.session_key'),
            ['role' => 'owner']
        );

        $this->denied($request);
    }

    public function test_reserved_address_is_rejected(): void
    {
        $this->invalid(['slug' => 'admin'], 'slug');
    }

    public function test_invalid_address_is_rejected(): void
    {
        $this->invalid(['slug' => 'My Academy!'], 'slug');
    }

    public function test_existing_academy_address_is_rejected(): void
    {
        $slug = DB::table('organizations')->value('slug');

        $this->assertNotNull($slug);

        $this->invalid(['slug' => $slug], 'slug');
    }

    public function test_duplicate_prefix_is_rejected(): void
    {
        $prefix = DB::table('organizations')
            ->value('student_code_prefix');

        $this->assertNotNull($prefix);

        $this->invalid(
            ['student_code_prefix' => $prefix],
            'student_code_prefix'
        );
    }

    public function test_lowercase_prefix_is_rejected(): void
    {
        $this->invalid(
            ['student_code_prefix' => 'abc'],
            'student_code_prefix'
        );
    }

    public function test_special_character_prefix_is_rejected(): void
    {
        $this->invalid(
            ['student_code_prefix' => 'A-MA'],
            'student_code_prefix'
        );
    }

    public function test_invalid_owner_email_is_rejected(): void
    {
        $this->invalid(
            ['owner_email' => 'invalid-email'],
            'owner_email'
        );
    }

    public function test_business_field_injection_is_rejected(): void
    {
        $this->invalid(
            ['monthly_fee_minor' => 10000],
            'academy'
        );
    }

    public function test_owner_role_injection_is_rejected(): void
    {
        $this->invalid(
            ['owner_user_id' => 1],
            'academy'
        );
    }

    public function test_preflight_does_not_create_academy(): void
    {
        [$user, $request] = $this->fixture();

        $tables = [
            'organizations',
            'organization_memberships',
            'organization_user_roles',
            'student_prefix_registry',
            'users',
        ];

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }

        $this->service()->check(
            $request,
            $this->payload()
        );

        foreach ($before as $table => $count) {
            $this->assertSame(
                $count,
                DB::table($table)->count()
            );
        }

        $this->assertDatabaseMissing(
            'organization_memberships',
            ['user_id' => $user->id]
        );
    }

    public function test_existing_technical_permissions_preserved(): void
    {
        [$user] = $this->fixture();

        $permissions = app(
            PlatformDeveloperAuthorization::class
        )->permissions($user);

        $this->assertCount(8, $permissions);

        $this->assertFalse(
            $permissions->contains('payments.approve')
        );

        $this->assertFalse(
            $permissions->contains('permissions.assign')
        );
    }
}
