<?php

namespace Tests\Feature\Authorization;

use App\Models\Organization;
use App\Models\Student;
use App\Services\OrganizationStudentCodeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class OrganizationStudentCodeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $local;

    private Organization $external;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'organization.authorization_enabled' => true,
            'organization.switching_enabled' => false,
        ]);

        $this->local = Organization::query()
            ->where('slug', config('organization.default_slug'))
            ->firstOrFail();

        $this->external = new Organization;

        $this->external->forceFill([
            'name' => 'External Academy',
            'slug' => 'external-sequence-academy',
            'student_code_prefix' => 'EXT',
            'is_active' => true,
        ])->saveOrFail();
    }

    private function next(
        Organization $organization,
        string $date = '2026-12-01'
    ): string {
        return DB::transaction(fn () => app(OrganizationStudentCodeService::class)
            ->next($organization->id, $date)
        );
    }

    public function test_organizations_have_independent_sequences(): void
    {
        $this->assertSame(
            '1MA-2026120001',
            $this->next($this->local)
        );

        $this->assertSame(
            'EXT-2026120001',
            $this->next($this->external)
        );

        $this->assertSame(
            '1MA-2026120002',
            $this->next($this->local)
        );

        $this->assertSame(
            'EXT-2026120002',
            $this->next($this->external)
        );
    }

    public function test_new_month_resets_only_its_own_sequence(): void
    {
        $this->next($this->local);
        $this->next($this->external);

        $this->assertSame(
            '1MA-2027010001',
            $this->next($this->local, '2027-01-01')
        );

        $this->assertSame(
            'EXT-2026120002',
            $this->next($this->external)
        );
    }

    public function test_backdated_joining_month_is_supported(): void
    {
        $this->assertSame(
            'EXT-2025030001',
            $this->next($this->external, '2025-03-01')
        );
    }

    public function test_historical_deleted_student_code_is_not_reused(): void
    {
        $student = new Student;

        $student->forceFill([
            'organization_id' => $this->local->id,
            'student_code' => '1MA-2026120042',
            'name' => 'Historical Student',
            'belt_rank' => 'white',
            'status' => 'withdrawn',
            'joined_at' => '2026-12-01',
        ])->saveOrFail();

        $student->delete();

        $this->assertSame(
            '1MA-2026120043',
            $this->next($this->local)
        );
    }

    public function test_legacy_counter_is_preserved(): void
    {
        DB::table('student_code_sequences')->insert([
            'organization_id' => $this->local->id,
            'period' => '202612',
            'last_number' => 25,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            '1MA-2026120026',
            $this->next($this->local)
        );

        $this->assertSame(
            'EXT-2026120001',
            $this->next($this->external)
        );
    }

    public function test_sequence_rolls_back_with_transaction(): void
    {
        try {
            DB::transaction(function () {
                $this->next($this->local);

                throw new LogicException('Test rollback');
            });
        } catch (LogicException $exception) {
            $this->assertSame(
                'Test rollback',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            '1MA-2026120001',
            $this->next($this->local)
        );
    }

    public function test_monthly_limit_is_enforced(): void
    {
        DB::table('organization_student_sequences')->insert([
            'organization_id' => $this->local->id,
            'period' => '202612',
            'last_number' => 9999,
        ]);

        $this->expectException(ValidationException::class);

        $this->next($this->local);
    }

    public function test_inactive_organization_is_rejected(): void
    {
        $this->external->forceFill([
            'is_active' => false,
        ])->saveOrFail();

        $this->expectException(
            ModelNotFoundException::class
        );

        $this->next($this->external);
    }

    public function test_service_is_locked_before_cutover(): void
    {
        config([
            'organization.authorization_enabled' => false,
        ]);

        $this->expectException(LogicException::class);

        $this->next($this->local);
    }

    public function test_invalid_prefix_is_rejected(): void
    {
        $this->external->forceFill([
            'student_code_prefix' => 'EXT_%',
        ])->saveOrFail();

        $this->expectException(LogicException::class);

        $this->next($this->external);
    }
}
