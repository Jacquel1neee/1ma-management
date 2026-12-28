<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademyBillingPeriod;
use App\Services\AcademyMembershipBillingService;
use App\Services\AcademyMembershipLifecycleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AcademyMembershipBillingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function freezeDate(string $date): void
    {
        CarbonImmutable::setTestNow(
            CarbonImmutable::parse(
                $date.' 12:00:00',
                'Asia/Kuala_Lumpur'
            )
        );
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_finance_schema_is_available(): void
    {
        foreach ([
            'academy_membership_plans',
            'academy_student_memberships',
            'academy_invoices',
            'academy_invoice_items',
            'academy_payment_submissions',
            'academy_payments',
            'academy_payment_allocations',
        ] as $table) {
            $this->assertTrue(
                DB::getSchemaBuilder()->hasTable($table)
            );
        }

        $this->assertTrue(
            DB::getSchemaBuilder()->hasColumns(
                'academy_student_memberships',
                ['billing_anchor_on', 'paused_on']
            )
        );
    }

    public function test_plan_creation_uses_academy_currency_and_exact_amounts(): void
    {
        $academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $actor = User::factory()->create();

        $service = app(
            AcademyMembershipLifecycleService::class
        );

        $plan = $service->createPlan(
            $academy->id,
            $actor->id,
            'Integration Monthly',
            'calendar',
            '130.00',
            '50.00'
        );

        $this->assertDatabaseHas(
            'academy_membership_plans',
            [
                'id' => $plan,
                'organization_id' => $academy->id,
                'billing_mode' => 'calendar',
                'monthly_fee_minor' => 13000,
                'registration_fee_minor' => 5000,
                'currency' => $academy->currency,
                'is_active' => true,
            ]
        );

        $service->disablePlan($academy->id, $plan);

        $this->assertDatabaseHas(
            'academy_membership_plans',
            [
                'id' => $plan,
                'is_active' => false,
                'monthly_fee_minor' => 13000,
            ]
        );
    }

    public function test_invalid_membership_cannot_generate_invoice(): void
    {
        $academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $actor = User::factory()->create();

        $this->expectException(\DomainException::class);

        app(AcademyMembershipBillingService::class)
            ->issue(
                $academy->id,
                99999999,
                $actor->id,
                '2026-12-28',
                '2026-12-28',
                7
            );
    }

    public function test_rolling_restart_preserves_new_anchor(): void
    {
        $service = app(AcademyBillingPeriod::class);

        $first = $service->calculate(
            'rolling',
            '2027-01-31',
            '2027-01-31'
        );

        $this->assertSame(
            '2027-02-28',
            $first['next']
        );

        $second = $service->calculate(
            'rolling',
            '2027-01-31',
            $first['next']
        );

        $this->assertSame(
            '2027-03-31',
            $second['next']
        );

        $resumed = $service->calculate(
            'rolling',
            '2027-04-15',
            '2027-04-15'
        );

        $this->assertSame(
            '2027-05-15',
            $resumed['next']
        );

        $this->assertSame(
            '2027-05-14',
            $resumed['end']
        );
    }

    public function test_calendar_bonus_is_limited_to_initial_period(): void
    {
        $service = app(AcademyBillingPeriod::class);

        $initial = $service->calculate(
            'calendar',
            '2026-12-28',
            '2026-12-28'
        );

        $this->assertTrue($initial['bonus']);

        $this->assertSame(
            '2027-01-01',
            $initial['next']
        );

        $next = $service->calculate(
            'calendar',
            '2026-12-28',
            $initial['next']
        );

        $this->assertFalse($next['bonus']);

        $this->assertSame(
            '2027-01-31',
            $next['end']
        );
    }

    public function test_invalid_payment_terms_are_rejected(): void
    {
        $this->expectException(\DomainException::class);

        app(AcademyMembershipBillingService::class)
            ->issue(
                1,
                1,
                1,
                '2026-12-28',
                '2026-12-28',
                -1
            );
    }

    private function makeFinanceStudent(int $organizationId): int
    {
        $student = new Student;

        $student->forceFill([
            'organization_id' => $organizationId,
            'student_code' => 'FIN-'.Str::upper(
                Str::random(12)
            ),
            'name' => 'Finance Integration Student',
            'belt_rank' => 'white',
            'status' => 'active',
            'joined_at' => '2026-12-28',
        ])->save();

        return (int) $student->id;
    }

    private function financeFixture(
        string $mode = 'calendar',
        string $date = '2026-12-28'
    ): array {
        $this->freezeDate($date);

        $academy = Organization::query()
            ->where('slug', '1ma-sungai-long')
            ->firstOrFail();

        $actor = User::factory()->create();

        $studentId = $this->makeFinanceStudent(
            (int) $academy->id
        );

        $service = app(
            AcademyMembershipLifecycleService::class
        );

        $planId = $service->createPlan(
            $academy->id,
            $actor->id,
            'Finance E2E Plan',
            $mode,
            '130.00',
            '50.00'
        );

        $membershipId = $service->enroll(
            $academy->id,
            $studentId,
            $planId,
            $actor->id,
            $date,
            7
        );

        return [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ];
    }

    public function test_calendar_enrollment_creates_registration_invoice(): void
    {
        [$academy, $actor, $studentId, $planId, $membershipId] =
            $this->financeFixture();

        $this->assertDatabaseHas(
            'academy_student_memberships',
            [
                'id' => $membershipId,
                'organization_id' => $academy->id,
                'student_id' => $studentId,
                'status' => 'active',
                'next_billing_on' => '2027-01-01',
                'monthly_fee_minor' => 13000,
            ]
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'membership_id' => $membershipId,
                'organization_id' => $academy->id,
                'total_minor' => 5000,
                'period_start' => '2026-12-28',
                'period_end' => '2026-12-31',
            ]
        );

        $invoiceId = DB::table('academy_invoices')
            ->where('membership_id', $membershipId)
            ->value('id');

        $this->assertDatabaseHas(
            'academy_invoice_items',
            [
                'invoice_id' => $invoiceId,
                'item_type' => 'monthly',
                'amount_minor' => 0,
            ]
        );

        $this->assertDatabaseHas(
            'academy_invoice_items',
            [
                'invoice_id' => $invoiceId,
                'item_type' => 'registration',
                'amount_minor' => 5000,
            ]
        );
    }

    public function test_duplicate_invoice_request_is_idempotent(): void
    {
        [$academy, $actor, $studentId, $planId, $membershipId] =
            $this->financeFixture();

        $this->freezeDate('2027-01-01');

        $billing = app(
            AcademyMembershipBillingService::class
        );

        $first = $billing->issue(
            $academy->id,
            $membershipId,
            $actor->id,
            '2027-01-01',
            '2027-01-01',
            7
        );

        $second = $billing->issue(
            $academy->id,
            $membershipId,
            $actor->id,
            '2027-01-01',
            '2027-01-01',
            7
        );

        $this->assertNotNull($first);
        $this->assertSame($first, $second);

        $this->assertSame(
            2,
            DB::table('academy_invoices')
                ->where('membership_id', $membershipId)
                ->count()
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'id' => $first,
                'total_minor' => 13000,
            ]
        );

        $this->assertDatabaseHas(
            'academy_student_memberships',
            [
                'id' => $membershipId,
                'next_billing_on' => '2027-02-01',
            ]
        );
    }

    public function test_pause_preserves_debt_and_resume_restarts_billing(): void
    {
        [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ] = $this->financeFixture();

        $this->freezeDate('2026-12-30');

        $service->pause(
            $academy->id,
            $membershipId
        );

        $this->assertDatabaseHas(
            'academy_student_memberships',
            [
                'id' => $membershipId,
                'status' => 'paused',
                'next_billing_on' => null,
                'paused_on' => '2026-12-30',
            ]
        );

        $this->freezeDate('2027-02-15');

        $result = app(
            AcademyMembershipBillingService::class
        )->issue(
            $academy->id,
            $membershipId,
            $actor->id,
            '2027-01-01',
            '2027-02-15',
            7
        );

        $this->assertNull($result);

        $balance = $service->balances(
            $academy->id,
            $studentId,
            '2027-02-15'
        );

        $this->assertSame(
            5000,
            $balance[$academy->currency]['overdue_minor']
        );

        $service->resume(
            $academy->id,
            $membershipId,
            $actor->id,
            7
        );

        $this->assertDatabaseHas(
            'academy_student_memberships',
            [
                'id' => $membershipId,
                'status' => 'active',
                'starts_on' => '2026-12-28',
                'next_billing_on' => '2027-03-01',
                'paused_on' => null,
            ]
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'membership_id' => $membershipId,
                'period_start' => '2027-02-15',
                'total_minor' => 13000,
            ]
        );

        $this->assertSame(
            2,
            DB::table('academy_invoices')
                ->where('membership_id', $membershipId)
                ->count()
        );

        $balance = $service->balances(
            $academy->id,
            $studentId,
            '2027-02-15'
        );

        $this->assertSame(
            18000,
            $balance[$academy->currency]['outstanding_minor']
        );

        $this->assertSame(
            5000,
            $balance[$academy->currency]['overdue_minor']
        );
    }

    public function test_rolling_resume_preserves_enrollment_date(): void
    {
        [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ] = $this->financeFixture(
            'rolling',
            '2027-01-31'
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'membership_id' => $membershipId,
                'total_minor' => 18000,
                'period_end' => '2027-02-27',
            ]
        );

        $this->freezeDate('2027-02-10');

        $service->pause(
            $academy->id,
            $membershipId
        );

        $this->freezeDate('2027-04-15');

        $service->resume(
            $academy->id,
            $membershipId,
            $actor->id,
            7
        );

        $this->assertDatabaseHas(
            'academy_student_memberships',
            [
                'id' => $membershipId,
                'starts_on' => '2027-01-31',
                'billing_anchor_on' => '2027-04-15',
                'next_billing_on' => '2027-05-15',
            ]
        );

        $this->assertDatabaseHas(
            'academy_invoices',
            [
                'membership_id' => $membershipId,
                'period_start' => '2027-04-15',
                'period_end' => '2027-05-14',
                'total_minor' => 13000,
            ]
        );
    }

    public function test_duplicate_enrollment_is_rejected(): void
    {
        [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ] = $this->financeFixture();

        $this->expectException(\DomainException::class);

        $service->enroll(
            $academy->id,
            $studentId,
            $planId,
            $actor->id,
            '2026-12-28',
            7
        );
    }

    public function test_external_academy_cannot_issue_membership_invoice(): void
    {
        [$academy, $actor, $studentId, $planId, $membershipId] =
            $this->financeFixture();

        $external = new Organization;

        $external->forceFill([
            'name' => 'Finance External Academy',
            'slug' => 'finance-external',
            'student_code_prefix' => 'FINEXT',
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'locale' => 'en',
            'is_active' => true,
        ])->save();

        $this->expectException(\DomainException::class);

        app(AcademyMembershipBillingService::class)
            ->issue(
                $external->id,
                $membershipId,
                $actor->id,
                '2026-12-28',
                '2026-12-28',
                7
            );
    }

    private function financePaymentSubmission(
        int $organizationId,
        int $invoiceId,
        int $actorId,
        int $amount,
        string $status = 'pending'
    ): int {
        return DB::table('academy_payment_submissions')
            ->insertGetId([
                'organization_id' => $organizationId,
                'invoice_id' => $invoiceId,
                'amount_minor' => $amount,
                'currency' => 'MYR',
                'transferred_on' => '2026-12-28',
                'transfer_reference' => 'TEST-'.uniqid(),
                'proof_path' => 'testing/payment-proof.jpg',
                'proof_sha256' => hash('sha256', 'test-proof'),
                'status' => $status,
                'submitted_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function financePaymentAllocation(
        int $organizationId,
        int $submissionId,
        int $invoiceId,
        int $actorId,
        int $amount
    ): void {
        $paymentId = DB::table('academy_payments')
            ->insertGetId([
                'organization_id' => $organizationId,
                'submission_id' => $submissionId,
                'amount_minor' => $amount,
                'currency' => 'MYR',
                'received_on' => '2026-12-28',
                'bank_reference' => 'BANK-'.uniqid(),
                'confirmed_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('academy_payment_allocations')->insert([
            'organization_id' => $organizationId,
            'payment_id' => $paymentId,
            'invoice_id' => $invoiceId,
            'amount_minor' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_pending_payment_does_not_reduce_balance(): void
    {
        [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ] = $this->financeFixture();

        $invoiceId = DB::table('academy_invoices')
            ->where('membership_id', $membershipId)
            ->value('id');

        $this->financePaymentSubmission(
            $academy->id,
            $invoiceId,
            $actor->id,
            5000
        );

        $balance = $service->balances(
            $academy->id,
            $studentId,
            '2027-01-10'
        );

        $this->assertSame(
            5000,
            $balance['MYR']['outstanding_minor']
        );

        $this->assertSame(
            5000,
            $balance['MYR']['overdue_minor']
        );
    }

    public function test_confirmed_partial_payment_reduces_balance(): void
    {
        [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ] = $this->financeFixture();

        $invoiceId = DB::table('academy_invoices')
            ->where('membership_id', $membershipId)
            ->value('id');

        $submissionId = $this->financePaymentSubmission(
            $academy->id,
            $invoiceId,
            $actor->id,
            2000,
            'confirmed'
        );

        $this->financePaymentAllocation(
            $academy->id,
            $submissionId,
            $invoiceId,
            $actor->id,
            2000
        );

        $balance = $service->balances(
            $academy->id,
            $studentId,
            '2027-01-10'
        );

        $this->assertSame(
            3000,
            $balance['MYR']['outstanding_minor']
        );

        $this->assertSame(
            3000,
            $balance['MYR']['overdue_minor']
        );
    }

    public function test_confirmed_full_payment_clears_balance(): void
    {
        [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ] = $this->financeFixture();

        $invoiceId = DB::table('academy_invoices')
            ->where('membership_id', $membershipId)
            ->value('id');

        foreach ([2000, 3000] as $amount) {
            $submissionId = $this->financePaymentSubmission(
                $academy->id,
                $invoiceId,
                $actor->id,
                $amount,
                'confirmed'
            );

            $this->financePaymentAllocation(
                $academy->id,
                $submissionId,
                $invoiceId,
                $actor->id,
                $amount
            );
        }

        $balance = $service->balances(
            $academy->id,
            $studentId,
            '2027-01-10'
        );

        $this->assertSame(
            0,
            $balance['MYR']['outstanding_minor'] ?? 0
        );

        $this->assertSame(
            0,
            $balance['MYR']['overdue_minor'] ?? 0
        );
    }

    public function test_unconfirmed_allocation_is_not_counted_as_payment(): void
    {
        [
            $academy,
            $actor,
            $studentId,
            $planId,
            $membershipId,
            $service,
        ] = $this->financeFixture();

        $invoiceId = DB::table('academy_invoices')
            ->where('membership_id', $membershipId)
            ->value('id');

        $submissionId = $this->financePaymentSubmission(
            $academy->id,
            $invoiceId,
            $actor->id,
            5000,
            'pending'
        );

        $this->financePaymentAllocation(
            $academy->id,
            $submissionId,
            $invoiceId,
            $actor->id,
            5000
        );

        $balance = $service->balances(
            $academy->id,
            $studentId,
            '2027-01-10'
        );

        $this->assertSame(
            5000,
            $balance['MYR']['outstanding_minor']
        );
    }
}
