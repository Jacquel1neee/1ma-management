<?php

namespace Tests\Feature\Authorization;

use App\Services\AcademyModuleRuntime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AcademyModuleRuntimeTest extends TestCase
{
    private function runtime(): AcademyModuleRuntime
    {
        return app(AcademyModuleRuntime::class);
    }

    public function test_disabled_enforcement_preserves_known_modules(): void
    {
        config(['academy-modules.enforcement_enabled' => false]);

        $this->assertTrue($this->runtime()->enabled(1, 'grading'));
        $this->assertFalse($this->runtime()->enabled(1, 'unknown'));
        $this->assertFalse($this->runtime()->enabled(0, 'grading'));
    }

    public function test_dependencies_are_not_automatically_enabled(): void
    {
        $this->assertFalse(
            $this->runtime()->availableIn('attendance', ['attendance'])
        );

        $this->assertTrue(
            $this->runtime()->availableIn(
                'attendance',
                ['attendance', 'students', 'coaching']
            )
        );
    }

    public function test_transitive_dependencies_are_required(): void
    {
        $this->assertFalse(
            $this->runtime()->availableIn('payroll', ['payroll', 'teaching'])
        );

        $this->assertTrue(
            $this->runtime()->availableIn(
                'payroll',
                ['payroll', 'teaching', 'coaching']
            )
        );
    }

    public function test_dependency_cycles_are_denied(): void
    {
        config([
            'academy-modules.dependencies.students' => ['grading'],
            'academy-modules.dependencies.grading' => ['students'],
        ]);

        $this->assertFalse(
            $this->runtime()->availableIn(
                'grading',
                ['grading', 'students']
            )
        );
    }

    public function test_invalid_dependency_configuration_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->runtime()->validateDependencies(['grading']);
    }

    public function test_valid_configuration_is_normalized(): void
    {
        $this->assertSame(
            ['grading', 'students'],
            $this->runtime()->validateDependencies(
                ['students', 'grading']
            )
        );
    }

    public function test_permission_mapping_does_not_grant_permissions(): void
    {
        $this->assertSame(
            ['grading'],
            $this->runtime()->modulesForPermission('grading.view')
        );

        $this->assertSame(
            ['finance'],
            $this->runtime()->modulesForPermission('payments.review')
        );

        $this->assertSame(
            [],
            $this->runtime()->modulesForPermission('settings.view')
        );
    }

    public function test_runtime_isolates_tenants_and_legacy_configuration(): void
    {
        $this->assertSame('sqlite', config('database.default'));

        $this->assertSame(
            ':memory:',
            config('database.connections.sqlite.database')
        );

        config([
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => true,
        ]);

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active');
        });

        Schema::create('academy_module_revisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedInteger('version');
            $table->text('enabled_modules');
        });

        try {
            DB::table('organizations')->insert([
                ['id' => 1, 'is_active' => true],
                ['id' => 2, 'is_active' => true],
                ['id' => 3, 'is_active' => true],
                ['id' => 4, 'is_active' => false],
            ]);

            DB::table('academy_module_revisions')->insert([
                [
                    'organization_id' => 1,
                    'version' => 1,
                    'enabled_modules' => json_encode(['students', 'grading']),
                ],
                [
                    'organization_id' => 2,
                    'version' => 1,
                    'enabled_modules' => json_encode(['students']),
                ],
            ]);

            $this->assertTrue($this->runtime()->enabled(1, 'grading'));
            $this->assertFalse($this->runtime()->enabled(2, 'grading'));
            $this->assertTrue($this->runtime()->enabled(3, 'grading'));
            $this->assertFalse($this->runtime()->enabled(4, 'grading'));
            $this->assertFalse($this->runtime()->enabled(99, 'grading'));

            $this->assertFalse(
                $this->runtime()->allowsPermission(2, 'grading.view')
            );

            DB::table('academy_module_revisions')->insert([
                'organization_id' => 1,
                'version' => 2,
                'enabled_modules' => json_encode(['students']),
            ]);

            $this->assertFalse($this->runtime()->enabled(1, 'grading'));

            config([
                'academy-modules.legacy_unconfigured_enabled' => false,
            ]);

            $this->assertFalse($this->runtime()->enabled(3, 'grading'));

            DB::table('academy_module_revisions')->insert([
                'organization_id' => 2,
                'version' => 2,
                'enabled_modules' => 'invalid-json',
            ]);

            $this->assertFalse($this->runtime()->enabled(2, 'students'));
        } finally {
            Schema::dropIfExists('academy_module_revisions');
            Schema::dropIfExists('organizations');
        }
    }
}
