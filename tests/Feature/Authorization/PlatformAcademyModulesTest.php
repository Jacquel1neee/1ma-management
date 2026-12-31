<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use App\Services\AcademyModuleRegistry;
use App\Services\AcademyModuleRuntime;
use App\Services\PlatformAcademyCreation;
use App\Services\PlatformAcademyModules;
use App\Services\PlatformContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PlatformAcademyModulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function service(): PlatformAcademyCreation
    {
        return app(PlatformAcademyCreation::class);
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

    private function createAcademy(
        Request $request,
        array $changes = []
    ): array {
        return $this->service()->create(
            $request,
            array_replace($this->payload(), $changes),
            'PlatformTest123!'
        );
    }

    private function modules(): PlatformAcademyModules
    {
        return app(PlatformAcademyModules::class);
    }

    private function registry(): AcademyModuleRegistry
    {
        return app(AcademyModuleRegistry::class);
    }

    private function moduleFixture(): array
    {
        [$actor, $request] = $this->fixture();

        config([
            'academy-modules.management_enabled' => true,
            'academy-modules.authorized_user_ids' => [
                (int) $actor->id,
            ],
        ]);

        $org = DB::table('organizations')
            ->where('is_active', true)
            ->value('id');

        $this->assertNotNull($org);

        return [$actor, $request, (int) $org];
    }

    private function saveModules(
        Request $request,
        int $org,
        array $modules,
        int $version = 0
    ): array {
        return $this->modules()->replace(
            $request,
            $org,
            $modules,
            $version,
            'PlatformTest123!'
        );
    }

    private function moduleDenied(
        callable $operation,
        int $status
    ): void {
        try {
            $operation();

            $this->fail('Expected module denial.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(
                $status,
                $e->getStatusCode()
            );
        }
    }

    public function test_module_controls_disabled_by_default(): void
    {
        $this->assertFalse(
            config('academy-modules.management_enabled')
        );

        $this->assertFalse(
            config('academy-modules.enforcement_enabled')
        );

        $this->assertSame(
            [],
            config('academy-modules.authorized_user_ids')
        );
    }

    public function test_catalog_contains_thirteen_modules(): void
    {
        $this->assertCount(13, $this->registry()->catalog());

        foreach ($this->registry()->catalog() as $module) {
            $this->assertNotEmpty($module['en']);
            $this->assertNotEmpty($module['zh']);
        }
    }

    public function test_unconfigured_academy_has_no_revision(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $result = $this->modules()->overview($request, $org);

        $this->assertFalse($result['configured']);
        $this->assertSame(0, $result['version']);
        $this->assertSame([], $result['modules']);
    }

    public function test_developer_can_configure_modules(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $result = $this->saveModules(
            $request,
            $org,
            ['students', 'attendance']
        );

        $this->assertTrue($result['changed']);
        $this->assertSame(1, $result['version']);

        $this->assertTrue(
            $this->registry()->enabled($org, 'students')
        );

        $this->assertFalse(
            $this->registry()->enabled($org, 'finance')
        );
    }

    public function test_configuration_is_independent_per_academy(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $second = $this->createAcademy($request);

        $this->saveModules($request, $org, ['finance']);

        $this->saveModules(
            $request,
            $second['organization_id'],
            ['attendance']
        );

        $this->assertSame(
            ['finance'],
            $this->registry()->current($org)['modules']
        );

        $this->assertSame(
            ['attendance'],
            $this->registry()->current(
                $second['organization_id']
            )['modules']
        );
    }

    public function test_inactive_academy_has_no_effective_modules(): void
    {
        [, $request] = $this->moduleFixture();

        $second = $this->createAcademy($request);

        $org = $second['organization_id'];

        $this->saveModules($request, $org, ['finance']);

        $this->assertFalse(
            $this->registry()->enabled($org, 'finance')
        );
    }

    public function test_unknown_module_rejected(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->expectException(ValidationException::class);

        $this->saveModules($request, $org, ['unknown']);
    }

    public function test_duplicate_module_rejected(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->expectException(ValidationException::class);

        $this->saveModules(
            $request,
            $org,
            ['finance', 'finance']
        );
    }

    public function test_business_permission_injection_rejected(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->expectException(ValidationException::class);

        $this->saveModules(
            $request,
            $org,
            ['payments.approve']
        );
    }

    public function test_stale_configuration_rejected(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->saveModules($request, $org, ['students']);

        $this->moduleDenied(
            fn () => $this->saveModules(
                $request,
                $org,
                ['finance'],
                0
            ),
            409
        );

        $this->assertSame(
            ['students'],
            $this->registry()->current($org)['modules']
        );
    }

    public function test_configuration_version_increments(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->saveModules($request, $org, ['students']);

        $result = $this->saveModules(
            $request,
            $org,
            ['students', 'attendance'],
            1
        );

        $this->assertSame(2, $result['version']);

        $this->assertDatabaseCount(
            'academy_module_revisions',
            2
        );
    }

    public function test_identical_configuration_is_idempotent(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->saveModules(
            $request,
            $org,
            ['attendance', 'students']
        );

        $result = $this->saveModules(
            $request,
            $org,
            ['students', 'attendance'],
            1
        );

        $this->assertFalse($result['changed']);

        $this->assertDatabaseCount(
            'academy_module_revisions',
            1
        );
    }

    public function test_disabling_module_preserves_history(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->saveModules($request, $org, ['finance']);

        $this->saveModules($request, $org, [], 1);

        $this->assertFalse(
            $this->registry()->enabled($org, 'finance')
        );

        $this->assertDatabaseCount(
            'academy_module_revisions',
            2
        );

        $row = DB::table('academy_module_revisions')
            ->where('organization_id', $org)
            ->where('version', 2)
            ->first();

        $this->assertSame(
            ['finance'],
            json_decode($row->removed_modules, true)
        );
    }

    public function test_module_changes_record_developer(): void
    {
        [$actor, $request, $org] = $this->moduleFixture();

        $this->saveModules($request, $org, ['grading']);

        $this->assertDatabaseHas('academy_module_revisions', [
            'organization_id' => $org,
            'changed_by' => $actor->id,
            'version' => 1,
        ]);
    }

    public function test_preflight_authorization_is_not_module_authorization(): void
    {
        [, $request, $org] = $this->moduleFixture();

        config(['academy-modules.authorized_user_ids' => []]);

        $this->moduleDenied(
            fn () => $this->saveModules(
                $request,
                $org,
                ['finance']
            ),
            403
        );
    }

    public function test_module_management_feature_lock(): void
    {
        [, $request, $org] = $this->moduleFixture();

        config(['academy-modules.management_enabled' => false]);

        $this->moduleDenied(
            fn () => $this->saveModules(
                $request,
                $org,
                ['finance']
            ),
            404
        );
    }

    public function test_wrong_password_rejected(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->moduleDenied(
            fn () => $this->modules()->replace(
                $request,
                $org,
                ['finance'],
                0,
                'IncorrectPassword!'
            ),
            403
        );

        $this->assertDatabaseCount(
            'academy_module_revisions',
            0
        );
    }

    public function test_revoked_developer_rejected(): void
    {
        [$actor, $request, $org] = $this->moduleFixture();

        $actor->removeRole('developer');

        $this->moduleDenied(
            fn () => $this->modules()->overview($request, $org),
            403
        );
    }

    public function test_missing_platform_context_rejected(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $request->session()->forget(
            config('platform.session_key')
        );

        $this->moduleDenied(
            fn () => $this->modules()->overview($request, $org),
            403
        );
    }

    public function test_unknown_academy_rejected(): void
    {
        [, $request] = $this->moduleFixture();

        $this->moduleDenied(
            fn () => $this->saveModules(
                $request,
                999999999,
                ['finance']
            ),
            404
        );
    }

    public function test_module_configuration_does_not_grant_membership(): void
    {
        [$actor, $request, $org] = $this->moduleFixture();

        $this->saveModules(
            $request,
            $org,
            ['finance', 'payroll']
        );

        $this->assertDatabaseMissing(
            'organization_memberships',
            [
                'organization_id' => $org,
                'user_id' => $actor->id,
            ]
        );
    }

    public function test_configuration_preserves_business_data(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $tables = [
            'students',
            'academy_invoices',
            'academy_payments',
            'organization_memberships',
            'organization_user_roles',
        ];

        $counts = [];

        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $this->saveModules(
            $request,
            $org,
            ['finance', 'payroll', 'students']
        );

        $this->saveModules($request, $org, [], 1);

        foreach ($counts as $table => $count) {
            $this->assertSame(
                $count,
                DB::table($table)->count()
            );
        }
    }

    public function test_revision_failure_preserves_previous_configuration(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->saveModules($request, $org, ['students']);

        $this->assertSame('sqlite', DB::getDriverName());

        DB::unprepared(
            "CREATE TRIGGER module_revision_failure
             BEFORE INSERT ON academy_module_revisions
             BEGIN
             SELECT RAISE(ABORT, 'Intentional module failure');
             END"
        );

        try {
            $this->saveModules(
                $request,
                $org,
                ['finance'],
                1
            );

            $this->fail('Expected module revision failure.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'Intentional module failure',
                $e->getMessage()
            );
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS module_revision_failure'
            );
        }

        $this->assertSame(
            ['students'],
            $this->registry()->current($org)['modules']
        );

        $this->assertDatabaseCount(
            'academy_module_revisions',
            1
        );
    }

    public function test_module_security_rejects_missing_dependency(): void
    {
        [, $request, $org] = $this->moduleFixture();

        config([
            'academy-modules.enforcement_enabled' => true,
        ]);

        $this->expectException(ValidationException::class);

        $this->saveModules($request, $org, ['grading']);
    }

    public function test_module_security_accepts_free_grading_configuration(): void
    {
        [, $request, $org] = $this->moduleFixture();

        config([
            'academy-modules.enforcement_enabled' => true,
        ]);

        $result = $this->saveModules(
            $request,
            $org,
            ['students', 'grading']
        );

        $this->assertTrue($result['changed']);

        $this->assertSame(
            ['grading', 'students'],
            $result['modules']
        );

        $this->assertNotContains(
            'finance',
            $result['modules']
        );
    }

    public function test_module_security_invalid_dependency_preserves_revision(): void
    {
        [, $request, $org] = $this->moduleFixture();

        config([
            'academy-modules.enforcement_enabled' => true,
        ]);

        $this->saveModules(
            $request,
            $org,
            ['students', 'grading']
        );

        $before = $this->registry()->current($org);

        try {
            $this->saveModules(
                $request,
                $org,
                ['grading'],
                1
            );

            $this->fail('Invalid dependency was accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }

        $this->assertSame(
            $before,
            $this->registry()->current($org)
        );

        $this->assertSame(
            1,
            DB::table('academy_module_revisions')
                ->where('organization_id', $org)
                ->count()
        );
    }

    public function test_module_security_runtime_configuration_is_tenant_specific(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        $second = $this->createAcademy($request);

        $other = (int) $second['organization_id'];

        $this->assertGreaterThan(0, $other);
        $this->assertNotSame($org, $other);

        $this->assertDatabaseHas('organizations', [
            'id' => $org,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('organizations', [
            'id' => $other,
            'is_active' => false,
        ]);

        config([
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
        ]);

        $this->saveModules(
            $request,
            $org,
            ['students', 'grading']
        );

        $this->saveModules(
            $request,
            $other,
            ['students', 'finance']
        );

        $runtime = app(
            AcademyModuleRuntime::class
        );

        // Configuration may exist before academy activation.
        // Runtime access must remain unavailable.

        $this->assertFalse(
            $runtime->enabled($other, 'finance')
        );

        $this->assertSame(
            ['finance', 'students'],
            $this->registry()->current($other)['modules']
        );

        // Test-only fixture activation.
        // This does not invoke or modify production provisioning.
        // Owner activation is covered by its existing test suite.

        $this->assertSame(
            1,
            DB::table('organizations')
                ->where('id', $other)
                ->where('is_active', false)
                ->update([
                    'is_active' => true,
                    'updated_at' => now(),
                ])
        );

        $this->assertDatabaseHas('organizations', [
            'id' => $other,
            'is_active' => true,
        ]);

        // Both academies are now active.
        // Their effective module configurations must remain independent.

        $this->assertTrue(
            $runtime->enabled($org, 'grading')
        );

        $this->assertFalse(
            $runtime->enabled($other, 'grading')
        );

        $this->assertFalse(
            $runtime->enabled($org, 'finance')
        );

        $this->assertTrue(
            $runtime->enabled($other, 'finance')
        );

        $this->assertTrue(
            $runtime->enabled($org, 'students')
        );

        $this->assertTrue(
            $runtime->enabled($other, 'students')
        );
    }

    public function test_module_security_dependency_removal_is_rejected(): void
    {
        [, $request, $org] = $this->moduleFixture();

        config([
            'academy-modules.enforcement_enabled' => true,
        ]);

        $this->saveModules(
            $request,
            $org,
            [
                'students',
                'coaching',
                'attendance',
            ]
        );

        $this->expectException(ValidationException::class);

        $this->saveModules(
            $request,
            $org,
            ['students', 'attendance'],
            1
        );
    }

    public function test_module_security_inactive_academy_denies_all_runtime_modules(): void
    {
        [, $request, $org] = $this->moduleFixture();

        $second = $this->createAcademy($request);

        $other = (int) $second['organization_id'];

        config([
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
        ]);

        $this->saveModules(
            $request,
            $org,
            ['students', 'finance']
        );

        $this->saveModules(
            $request,
            $other,
            ['students', 'finance', 'grading']
        );

        $runtime = app(
            AcademyModuleRuntime::class
        );

        $this->assertDatabaseHas('organizations', [
            'id' => $other,
            'is_active' => false,
        ]);

        $this->assertSame(
            ['finance', 'grading', 'students'],
            $this->registry()->current($other)['modules']
        );

        foreach (
            array_keys($this->registry()->catalog()) as $module
        ) {
            $this->assertFalse(
                $runtime->enabled($other, $module),
                "Inactive academy exposed module: {$module}"
            );
        }

        $this->assertTrue(
            $runtime->enabled($org, 'finance')
        );

        $this->assertTrue(
            $runtime->enabled($org, 'students')
        );

        $this->assertFalse(
            $runtime->enabled($org, 'grading')
        );
    }
}
