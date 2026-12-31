<?php

namespace Tests\Feature\Authorization;

use App\Services\AcademyFinancialModuleBoundary;
use App\Services\AcademyModuleRuntime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AcademyFinancialModuleBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            'sqlite',
            DB::connection()->getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        $this->assertSame(0, DB::transactionLevel());

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active');
        });

        DB::table('organizations')->insert([
            ['id' => 101, 'is_active' => true],
            ['id' => 202, 'is_active' => true],
            ['id' => 303, 'is_active' => false],
        ]);

        config([
            'organization.authorization_enabled' => true,
            'academy-modules.enforcement_enabled' => true,
        ]);
    }

    private function boundary(): AcademyFinancialModuleBoundary
    {
        return app(AcademyFinancialModuleBoundary::class);
    }

    private function runtime()
    {
        $runtime = Mockery::mock(AcademyModuleRuntime::class);

        $this->app->instance(
            AcademyModuleRuntime::class,
            $runtime
        );

        return $runtime;
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();

            $this->fail('Expected financial boundary denial.');
        } catch (HttpException $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_disabled_enforcement_preserves_legacy_behavior(): void
    {
        config([
            'academy-modules.enforcement_enabled' => false,
        ]);

        $this->runtime()->shouldNotReceive('requireEnabled');

        $this->boundary()->assertLocked(101);

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_enforcement_requires_organization_authorization(): void
    {
        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->runtime()->shouldNotReceive('requireEnabled');

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->boundary()->assertLocked(101)
            )
        );
    }

    public function test_financial_boundary_requires_transaction(): void
    {
        $this->runtime()->shouldNotReceive('requireEnabled');

        $this->denied(
            fn () => $this->boundary()->assertLocked(101)
        );
    }

    public function test_active_academy_checks_finance(): void
    {
        $this->runtime()
            ->shouldReceive('requireEnabled')
            ->once()
            ->with(101, 'finance');

        DB::transaction(
            fn () => $this->boundary()->assertLocked(101)
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_inactive_academy_is_denied(): void
    {
        $this->runtime()->shouldNotReceive('requireEnabled');

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->boundary()->assertLocked(303)
            )
        );
    }

    public function test_unknown_academy_is_denied(): void
    {
        $this->runtime()->shouldNotReceive('requireEnabled');

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->boundary()->assertLocked(404)
            )
        );
    }

    public function test_invalid_academy_id_is_denied(): void
    {
        $this->runtime()->shouldNotReceive('requireEnabled');

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->boundary()->assertLocked(0)
            )
        );
    }

    public function test_finance_denial_rolls_back_transaction(): void
    {
        $this->runtime()
            ->shouldReceive('requireEnabled')
            ->once()
            ->with(101, 'finance')
            ->andThrow(new HttpException(403));

        $this->denied(
            fn () => DB::transaction(function () {
                DB::table('organizations')->insert([
                    'id' => 505,
                    'is_active' => true,
                ]);

                $this->boundary()->assertLocked(101);
            })
        );

        $this->assertFalse(
            DB::table('organizations')
                ->where('id', 505)
                ->exists()
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_payroll_requires_both_modules(): void
    {
        $runtime = $this->runtime();

        $runtime->shouldReceive('requireEnabled')
            ->once()
            ->with(101, 'finance')
            ->ordered();

        $runtime->shouldReceive('requireEnabled')
            ->once()
            ->with(101, 'payroll')
            ->ordered();

        DB::transaction(
            fn () => $this->boundary()->assertLocked(
                101,
                ['finance', 'payroll']
            )
        );

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_payroll_denial_is_preserved(): void
    {
        $runtime = $this->runtime();

        $runtime->shouldReceive('requireEnabled')
            ->once()
            ->with(101, 'finance');

        $runtime->shouldReceive('requireEnabled')
            ->once()
            ->with(101, 'payroll')
            ->andThrow(new HttpException(403));

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->boundary()->assertLocked(
                    101,
                    ['finance', 'payroll']
                )
            )
        );
    }

    public function test_tenant_identifier_is_not_shared(): void
    {
        $runtime = $this->runtime();

        $runtime->shouldReceive('requireEnabled')
            ->once()
            ->with(101, 'finance');

        $runtime->shouldReceive('requireEnabled')
            ->once()
            ->with(202, 'finance')
            ->andThrow(new HttpException(403));

        DB::transaction(
            fn () => $this->boundary()->assertLocked(101)
        );

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->boundary()->assertLocked(202)
            )
        );
    }

    public function test_empty_module_requirement_is_denied(): void
    {
        $this->runtime()->shouldNotReceive('requireEnabled');

        $this->denied(
            fn () => DB::transaction(
                fn () => $this->boundary()->assertLocked(101, [])
            )
        );
    }
}
