<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AcademyMembershipBillingService
{
    public function __construct(
        private AcademyBillingPeriod $periods
    ) {}

    private function query(string $table, int $organizationId)
    {
        return DB::table($table)
            ->where('organization_id', $organizationId);
    }

    public function issue(
        int $organizationId,
        int $membershipId,
        int $actorId,
        string $expectedCursor,
        string $today,
        int $dueDays
    ): ?int {
        if ($dueDays < 0 || $dueDays > 90) {
            throw new DomainException('Invalid payment terms.');
        }

        return DB::transaction(function () use (
            $organizationId,
            $membershipId,
            $actorId,
            $expectedCursor,
            $today,
            $dueDays
        ) {
            $organization = DB::table('organizations')
                ->where('id', $organizationId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $organization) {
                throw new DomainException('Academy unavailable.');
            }

            $membership = $this->query(
                'academy_student_memberships',
                $organizationId
            )->where('id', $membershipId)
                ->lockForUpdate()
                ->first();

            if (! $membership) {
                throw new DomainException('Membership unavailable.');
            }

            $existing = $this->query(
                'academy_invoices',
                $organizationId
            )->where('membership_id', $membershipId)
                ->where('billing_key', $expectedCursor)
                ->first();

            if ($existing) {
                return (int) $existing->id;
            }

            if (
                $membership->status !== 'active'
                || $membership->next_billing_on !== $expectedCursor
                || $expectedCursor > $today
                || (
                    $membership->ends_on !== null
                    && $expectedCursor > $membership->ends_on
                )
            ) {
                return null;
            }

            $student = $this->query('students', $organizationId)
                ->where('id', $membership->student_id)
                ->whereNull('deleted_at')
                ->where('status', 'active')
                ->first();

            if (! $student) {
                return null;
            }

            $period = $this->periods->calculate(
                $membership->billing_mode,
                $membership->billing_anchor_on ?? $membership->starts_on,
                $expectedCursor
            );

            $first = ! $this->query(
                'academy_invoices',
                $organizationId
            )->where('membership_id', $membershipId)->where('billing_key', 'not like', 'grading:%')
                ->where('billing_key', 'not like', 'competition:%')
                ->where('billing_key', 'not like', 'team-fee:%')
                ->where('billing_key', 'not like', 'equipment:%')->exists();

            $monthly = $first && $period['bonus']
                ? 0
                : (int) $membership->monthly_fee_minor;

            $registration = $first
                ? (int) $membership->registration_fee_minor
                : 0;

            $now = now();

            $invoiceId = DB::table('academy_invoices')
                ->insertGetId([
                    'organization_id' => $organizationId,
                    'student_id' => $membership->student_id,
                    'membership_id' => $membershipId,
                    'invoice_number' => 'INV-'.Str::ulid(),
                    'billing_key' => $expectedCursor,
                    'period_start' => $period['start'],
                    'period_end' => $period['end'],
                    'issued_on' => $today,
                    'due_on' => CarbonImmutable::parse($today)
                        ->addDays($dueDays)->toDateString(),
                    'currency' => $membership->currency,
                    'total_minor' => $monthly + $registration,
                    'status' => $monthly + $registration === 0
                        ? 'paid' : 'issued',
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            $items = [
                'monthly' => [
                    $period['bonus']
                        ? 'First partial month bonus'
                        : 'Monthly membership fee',
                    $monthly,
                ],
            ];

            if ($first) {
                $items['registration'] = [
                    'Registration fee',
                    $registration,
                ];
            }

            foreach ($items as $type => [$description, $amount]) {
                DB::table('academy_invoice_items')->insert([
                    'organization_id' => $organizationId,
                    'invoice_id' => $invoiceId,
                    'item_type' => $type,
                    'description' => $description,
                    'amount_minor' => $amount,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->query(
                'academy_student_memberships',
                $organizationId
            )->where('id', $membershipId)->update([
                'next_billing_on' => $period['next'],
                'updated_at' => $now,
            ]);

            return (int) $invoiceId;
        }, 3);
    }
}
