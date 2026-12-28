<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class AcademyMembershipLifecycleService
{
    public function __construct(
        private AcademyBillingPeriod $periods,
        private AcademyMembershipBillingService $billing
    ) {}

    private function query(string $table, int $organizationId)
    {
        return DB::table($table)
            ->where('organization_id', $organizationId);
    }

    private function lockAcademy(int $organizationId): object
    {
        $academy = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        if (! $academy) {
            throw new DomainException('Academy unavailable.');
        }

        return $academy;
    }

    public function createPlan(
        int $organizationId,
        int $actorId,
        string $name,
        string $mode,
        string $monthlyFee,
        string $registrationFee
    ): int {
        $name = trim($name);

        if (
            $name === ''
            || mb_strlen($name) > 120
            || ! in_array($mode, ['calendar', 'rolling'], true)
        ) {
            throw new DomainException('Invalid membership plan.');
        }

        return DB::transaction(function () use (
            $organizationId,
            $actorId,
            $name,
            $mode,
            $monthlyFee,
            $registrationFee
        ) {
            $academy = $this->lockAcademy($organizationId);

            return (int) DB::table('academy_membership_plans')
                ->insertGetId([
                    'organization_id' => $organizationId,
                    'name' => $name,
                    'billing_mode' => $mode,
                    'monthly_fee_minor' => $this->periods->minor($monthlyFee),
                    'registration_fee_minor' => $this->periods->minor($registrationFee),
                    'currency' => $academy->currency,
                    'is_active' => true,
                    'created_by' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }, 3);
    }

    public function disablePlan(
        int $organizationId,
        int $planId
    ): void {
        DB::transaction(function () use ($organizationId, $planId) {
            $this->lockAcademy($organizationId);

            $plan = $this->query(
                'academy_membership_plans',
                $organizationId
            )->where('id', $planId)->lockForUpdate()->first();

            if (! $plan) {
                throw new DomainException('Plan unavailable.');
            }

            $this->query('academy_membership_plans', $organizationId)
                ->where('id', $planId)
                ->update([
                    'is_active' => false,
                    'updated_at' => now(),
                ]);
        }, 3);
    }

    public function enroll(
        int $organizationId,
        int $studentId,
        int $planId,
        int $actorId,
        string $startsOn,
        int $dueDays
    ): int {
        return DB::transaction(function () use (
            $organizationId,
            $studentId,
            $planId,
            $actorId,
            $startsOn,
            $dueDays
        ) {
            $academy = $this->lockAcademy($organizationId);

            $today = CarbonImmutable::now($academy->timezone)
                ->toDateString();

            if ($startsOn !== $today) {
                throw new DomainException(
                    'Enrollment must start on the current academy date.'
                );
            }

            $student = $this->query('students', $organizationId)
                ->where('id', $studentId)
                ->whereNull('deleted_at')
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            $plan = $this->query(
                'academy_membership_plans',
                $organizationId
            )->where('id', $planId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $student || ! $plan) {
                throw new DomainException(
                    'Student or membership plan unavailable.'
                );
            }

            if ($this->query(
                'academy_student_memberships',
                $organizationId
            )->where('student_id', $studentId)->exists()) {
                throw new DomainException(
                    'Student already has a membership.'
                );
            }

            $membershipId = DB::table('academy_student_memberships')
                ->insertGetId([
                    'organization_id' => $organizationId,
                    'student_id' => $studentId,
                    'plan_id' => $planId,
                    'starts_on' => $startsOn,
                    'billing_anchor_on' => $startsOn,
                    'paused_on' => null,
                    'ends_on' => null,
                    'next_billing_on' => $startsOn,
                    'status' => 'active',
                    'billing_mode' => $plan->billing_mode,
                    'monthly_fee_minor' => $plan->monthly_fee_minor,
                    'registration_fee_minor' => $plan->registration_fee_minor,
                    'currency' => $plan->currency,
                    'created_by' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            $invoiceId = $this->billing->issue(
                $organizationId,
                (int) $membershipId,
                $actorId,
                $startsOn,
                $today,
                $dueDays
            );

            if ($invoiceId === null) {
                throw new DomainException(
                    'Initial invoice could not be generated.'
                );
            }

            return (int) $membershipId;
        }, 3);
    }

    public function pause(
        int $organizationId,
        int $membershipId
    ): void {
        DB::transaction(function () use (
            $organizationId,
            $membershipId
        ) {
            $academy = $this->lockAcademy($organizationId);

            $today = CarbonImmutable::now($academy->timezone)
                ->toDateString();

            $membership = $this->query(
                'academy_student_memberships',
                $organizationId
            )->where('id', $membershipId)
                ->lockForUpdate()
                ->first();

            if (! $membership || $membership->status !== 'active') {
                throw new DomainException(
                    'Active membership required.'
                );
            }

            if (
                $membership->next_billing_on !== null
                && $membership->next_billing_on < $today
            ) {
                throw new DomainException(
                    'Generate outstanding billing periods before pausing.'
                );
            }

            $this->query(
                'academy_student_memberships',
                $organizationId
            )->where('id', $membershipId)->update([
                'status' => 'paused',
                'paused_on' => $today,
                'next_billing_on' => null,
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public function resume(
        int $organizationId,
        int $membershipId,
        int $actorId,
        int $dueDays
    ): void {
        DB::transaction(function () use (
            $organizationId,
            $membershipId,
            $actorId,
            $dueDays
        ) {
            $academy = $this->lockAcademy($organizationId);

            $today = CarbonImmutable::now($academy->timezone)
                ->toDateString();

            $membership = $this->query(
                'academy_student_memberships',
                $organizationId
            )->where('id', $membershipId)
                ->lockForUpdate()
                ->first();

            if (! $membership || $membership->status !== 'paused') {
                throw new DomainException(
                    'Paused membership required.'
                );
            }

            $student = $this->query('students', $organizationId)
                ->where('id', $membership->student_id)
                ->whereNull('deleted_at')
                ->where('status', 'active')
                ->first();

            if (! $student) {
                throw new DomainException('Active student required.');
            }

            $lastPeriod = $this->query(
                'academy_invoices',
                $organizationId
            )->where('membership_id', $membershipId)
                ->max('period_end');

            $cursor = $today;

            if ($lastPeriod && $lastPeriod >= $today) {
                $cursor = CarbonImmutable::parse($lastPeriod)
                    ->addDay()->toDateString();
            }

            $this->query(
                'academy_student_memberships',
                $organizationId
            )->where('id', $membershipId)->update([
                'status' => 'active',
                'billing_anchor_on' => $membership->billing_mode === 'rolling'
                    ? $cursor
                    : ($membership->billing_anchor_on ?? $membership->starts_on),
                'paused_on' => null,
                'next_billing_on' => $cursor,
                'updated_at' => now(),
            ]);

            if ($cursor <= $today) {
                $invoiceId = $this->billing->issue(
                    $organizationId,
                    $membershipId,
                    $actorId,
                    $cursor,
                    $today,
                    $dueDays
                );

                if ($invoiceId === null) {
                    throw new DomainException(
                        'Resume invoice could not be generated.'
                    );
                }
            }
        }, 3);
    }

    public function balances(
        int $organizationId,
        int $studentId,
        string $today
    ): array {
        $invoices = $this->query(
            'academy_invoices',
            $organizationId
        )->where('student_id', $studentId)
            ->whereIn('status', ['issued', 'partial', 'paid'])
            ->get();

        $balances = [];

        foreach ($invoices as $invoice) {
            $received = (int) DB::table(
                'academy_payment_allocations as allocations'
            )->join('academy_payments as payments', function ($join) {
                $join->on('payments.id', '=', 'allocations.payment_id')
                    ->on(
                        'payments.organization_id',
                        '=',
                        'allocations.organization_id'
                    );
            })->join(
                'academy_payment_submissions as submissions',
                function ($join) {
                    $join->on(
                        'submissions.id',
                        '=',
                        'payments.submission_id'
                    )->on(
                        'submissions.organization_id',
                        '=',
                        'payments.organization_id'
                    );
                }
            )->where('allocations.organization_id', $organizationId)
                ->where('allocations.invoice_id', $invoice->id)
                ->where('submissions.status', 'confirmed')
                ->where('submissions.invoice_id', $invoice->id)
                ->where('payments.currency', $invoice->currency)
                ->sum('allocations.amount_minor');

            $outstanding = max(
                0,
                (int) $invoice->total_minor - $received
            );

            $currency = $invoice->currency;

            $balances[$currency] ??= [
                'outstanding_minor' => 0,
                'overdue_minor' => 0,
            ];

            $balances[$currency]['outstanding_minor'] += $outstanding;

            if ($invoice->due_on < $today) {
                $balances[$currency]['overdue_minor'] += $outstanding;
            }
        }

        return $balances;
    }
}
