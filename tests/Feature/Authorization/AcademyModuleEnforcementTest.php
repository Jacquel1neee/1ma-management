<?php

namespace Tests\Feature\Authorization;

use App\Http\Middleware\EnforceAcademyModules;
use App\Services\AcademyModuleRoutes;
use App\Services\AcademyModuleRuntime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AcademyModuleEnforcementTest extends TestCase
{
    private function routes(): AcademyModuleRoutes
    {
        return app(AcademyModuleRoutes::class);
    }

    public function test_student_routes_require_students_module(): void
    {
        foreach ([
            'admin.students.index',
            'admin.students.store',
            'admin.students.update',
            'admin.students.family.destroy',
        ] as $name) {
            $this->assertSame(
                ['students'],
                $this->routes()->modulesForRoute($name)
            );
        }
    }

    public function test_grading_routes_require_grading_module(): void
    {
        foreach ([
            'academy.grading.index',
            'academy.grading.events.store',
            'academy.grading.decision',
            'academy.grading.promote',
        ] as $name) {
            $this->assertSame(
                ['grading'],
                $this->routes()->modulesForRoute($name)
            );
        }
    }

    public function test_competition_payment_requires_finance(): void
    {
        $this->assertSame(
            ['competitions', 'finance', 'member_portal'],
            $this->routes()->modulesForRoute(
                'academy.competitions.payments.submit'
            )
        );
    }

    public function test_equipment_invoice_requires_finance(): void
    {
        $this->assertSame(
            ['equipment', 'finance'],
            $this->routes()->modulesForRoute(
                'academy.equipment.invoice'
            )
        );
    }

    public function test_payroll_is_separate_from_schedule(): void
    {
        $this->assertSame(
            ['payroll'],
            $this->routes()->modulesForRoute(
                'academy.operations.payroll'
            )
        );

        $this->assertSame(
            ['coaching'],
            $this->routes()->modulesForRoute(
                'academy.operations.schedule'
            )
        );
    }

    public function test_outgoing_finance_is_not_coaching(): void
    {
        $this->assertSame(
            ['finance'],
            $this->routes()->modulesForRoute(
                'academy.operations.outgoing.submit'
            )
        );
    }

    public function test_platform_and_account_routes_remain_independent(): void
    {
        foreach ([
            'platform.dashboard',
            'platform.leave',
            'organizations.switch',
            'account.role.switch',
            'academy.settings.show',
            'academy.invitations.accept',
            'bank.accounts.show',
            'password.force.update',
            'login',
        ] as $name) {
            $this->assertSame(
                [],
                $this->routes()->modulesForRoute($name)
            );
        }
    }

    public function test_member_portal_has_independent_module(): void
    {
        $this->assertSame(
            ['member_portal'],
            $this->routes()->modulesForRoute('member.dashboard')
        );

        $this->assertSame(
            ['grading', 'member_portal'],
            $this->routes()->modulesForRoute('academy.grading.parent')
        );
    }

    public function test_dependency_validation_rejects_missing_students(): void
    {
        $this->expectException(ValidationException::class);

        app(AcademyModuleRuntime::class)
            ->validateDependencies(['grading']);
    }

    public function test_free_grading_does_not_require_finance(): void
    {
        $this->assertSame(
            ['grading', 'students'],
            app(AcademyModuleRuntime::class)
                ->validateDependencies(['grading', 'students'])
        );
    }

    public function test_disabled_enforcement_preserves_route_access(): void
    {
        config(['academy-modules.enforcement_enabled' => false]);

        $this->assertTrue(
            $this->routes()->allows(1, 'academy.grading.index')
        );

        $this->assertTrue(
            $this->routes()->allows(1, 'academy.payments.review')
        );
    }

    public function test_middleware_is_registered_on_business_routes(): void
    {
        foreach ([
            'admin.students.index',
            'academy.grading.index',
            'academy.competitions.index',
            'academy.equipment.index',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);

            $middleware = app('router')
                ->gatherRouteMiddleware($route);

            $this->assertContains(
                EnforceAcademyModules::class,
                $middleware,
                $name
            );
        }
    }

    public function test_middleware_is_noop_when_disabled(): void
    {
        config(['academy-modules.enforcement_enabled' => false]);

        $request = Request::create('/academy/grading', 'GET');

        $response = app(EnforceAcademyModules::class)->handle(
            $request,
            fn () => response('preserved', 200)
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('preserved', $response->getContent());
    }

    public function test_route_resolution_is_tenant_specific(): void
    {
        $this->assertSame('sqlite', config('database.default'));

        $this->assertSame(
            ':memory:',
            config('database.connections.sqlite.database')
        );

        config([
            'academy-modules.enforcement_enabled' => true,
            'academy-modules.legacy_unconfigured_enabled' => false,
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
                ['id' => 3, 'is_active' => false],
            ]);

            foreach ([
                1 => ['students', 'grading', 'member_portal'],
                2 => ['students', 'finance', 'member_portal'],
                3 => ['students', 'grading'],
            ] as $id => $modules) {
                DB::table('academy_module_revisions')->insert([
                    'organization_id' => $id,
                    'version' => 1,
                    'enabled_modules' => json_encode($modules),
                ]);
            }

            $this->assertTrue(
                $this->routes()->allows(1, 'academy.grading.index')
            );

            $this->assertFalse(
                $this->routes()->allows(2, 'academy.grading.index')
            );

            $this->assertFalse(
                $this->routes()->allows(3, 'academy.grading.index')
            );

            $this->assertFalse(
                $this->routes()->allows(1, 'academy.payments.review')
            );

            $this->assertTrue(
                $this->routes()->allows(2, 'academy.payments.review')
            );

            $this->assertFalse(
                $this->routes()->allows(
                    1,
                    'academy.grading.parent.payment'
                )
            );

            DB::table('academy_module_revisions')->insert([
                'organization_id' => 1,
                'version' => 2,
                'enabled_modules' => json_encode(['students']),
            ]);

            $this->assertFalse(
                $this->routes()->allows(1, 'academy.grading.index')
            );

            $this->assertTrue(
                $this->routes()->allows(2, 'academy.payments.review')
            );
        } finally {
            Schema::dropIfExists('academy_module_revisions');
            Schema::dropIfExists('organizations');
        }
    }
}
