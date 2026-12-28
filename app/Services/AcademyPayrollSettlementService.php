<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyPayrollSettlementService
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    private function payable(
        Organization $academy,
        string $month
    ) {
        $localStart = CarbonImmutable::createFromFormat(
            '!Y-m',
            $month,
            $academy->timezone
        );

        return DB::table('academy_class_sessions as sessions')
            ->join(
                'academy_teaching_records as teaching',
                function ($join) {
                    $join->on(
                        'teaching.class_session_id',
                        '=',
                        'sessions.id'
                    )->on(
                        'teaching.organization_id',
                        '=',
                        'sessions.organization_id'
                    );
                }
            )->join(
                'academy_coach_profiles as profiles',
                function ($join) {
                    $join->on(
                        'profiles.id',
                        '=',
                        'sessions.coach_profile_id'
                    )->on(
                        'profiles.organization_id',
                        '=',
                        'sessions.organization_id'
                    );
                }
            )->join(
                'users as coaches',
                'coaches.id',
                '=',
                'profiles.user_id'
            )->leftJoin(
                'academy_payroll_settlement_items as items',
                function ($join) {
                    $join->on(
                        'items.class_session_id',
                        '=',
                        'sessions.id'
                    )->on(
                        'items.organization_id',
                        '=',
                        'sessions.organization_id'
                    );
                }
            )->where(
                'sessions.organization_id',
                $academy->id
            )->where(
                'sessions.status',
                'scheduled'
            )->where(
                'teaching.status',
                'approved'
            )->where(
                'sessions.starts_at_utc',
                '>=',
                $localStart->utc()->format('Y-m-d H:i:s')
            )->where(
                'sessions.starts_at_utc',
                '<',
                $localStart->addMonth()->utc()
                    ->format('Y-m-d H:i:s')
            )->where(
                'sessions.ends_at_utc',
                '<=',
                CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')
            )->whereNull('items.id');
    }

    public function settle(
        Request $request,
        array $data
    ): void {
        [$actor, $organizationId] =
            $this->authorization->owner(
                $request,
                (int) $data['organization_id']
            );

        $this->transaction->run(
            $actor,
            function (
                Organization $academy,
                User $fresh
            ) use (
                $request,
                $data,
                $organizationId
            ) {
                $this->authorization->owner(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $academy->id === $organizationId,
                    403
                );

                $paidOn = $data['paid_on'];

                abort_if(
                    $paidOn > CarbonImmutable::now(
                        $academy->timezone
                    )->format('Y-m-d'),
                    422,
                    'Payment date cannot be in the future.'
                );

                $rows = $this->payable(
                    $academy,
                    $data['month']
                )->where(
                    'sessions.coach_profile_id',
                    $data['coach_profile_id']
                )->where(
                    'sessions.currency',
                    $data['currency']
                )->get([
                    'sessions.id',
                    'sessions.rate_snapshot_minor',
                    'sessions.ends_at_utc',
                ]);

                abort_if(
                    $rows->isEmpty(),
                    409,
                    'No approved unpaid classes.'
                );

                foreach ($rows as $row) {
                    $classDate = CarbonImmutable::parse(
                        $row->ends_at_utc,
                        'UTC'
                    )->setTimezone(
                        $academy->timezone
                    )->format('Y-m-d');

                    abort_if(
                        $paidOn < $classDate,
                        422,
                        'Payment precedes class completion.'
                    );
                }

                $total = (int) $rows->sum(
                    'rate_snapshot_minor'
                );

                // An accounting record only. No external
                // transfer or banking API is invoked.
                $settlementId = DB::table(
                    'academy_payroll_settlements'
                )->insertGetId([
                    'organization_id' => $organizationId,
                    'coach_profile_id' => $data['coach_profile_id'],
                    'period_month' => $data['month'],
                    'currency' => $data['currency'],
                    'total_minor' => $total,
                    'paid_on' => $paidOn,
                    'payment_reference' => $data['payment_reference'],
                    'recorded_by' => $fresh->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($rows as $row) {
                    DB::table(
                        'academy_payroll_settlement_items'
                    )->insert([
                        'organization_id' => $organizationId,
                        'settlement_id' => $settlementId,
                        'class_session_id' => $row->id,
                        'amount_minor' => $row->rate_snapshot_minor,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $this->audit->record(
                    module: 'payroll_settlement',
                    action: 'recorded',
                    actor: $fresh,
                    newValues: [
                        'settlement_id' => $settlementId,
                        'coach_profile_id' => (int) $data['coach_profile_id'],
                        'period_month' => $data['month'],
                        'class_count' => $rows->count(),
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function overview(
        Request $request,
        ?string $month
    ): array {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            in_array($role, ['owner', 'coach'], true),
            403
        );

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->firstOrFail();

        $month ??= CarbonImmutable::now(
            $academy->timezone
        )->format('Y-m');

        $unpaid = $this->payable($academy, $month);

        $history = DB::table(
            'academy_payroll_settlements as settlements'
        )->join(
            'academy_coach_profiles as profiles',
            function ($join) {
                $join->on(
                    'profiles.id',
                    '=',
                    'settlements.coach_profile_id'
                )->on(
                    'profiles.organization_id',
                    '=',
                    'settlements.organization_id'
                );
            }
        )->join(
            'users as coaches',
            'coaches.id',
            '=',
            'profiles.user_id'
        )->where(
            'settlements.organization_id',
            $organizationId
        )->where(
            'settlements.period_month',
            $month
        );

        if ($role === 'coach') {
            $unpaid->where(
                'profiles.user_id',
                $actor->id
            );

            $history->where(
                'profiles.user_id',
                $actor->id
            );
        }

        return [
            'academy' => $academy,
            'role' => $role,
            'month' => $month,
            'unpaid' => $unpaid->select([
                'sessions.coach_profile_id',
                'sessions.currency',
                'coaches.name as coach_name',
            ])->selectRaw(
                'COUNT(*) as class_count'
            )->selectRaw(
                'SUM(sessions.rate_snapshot_minor) as total_minor'
            )->groupBy(
                'sessions.coach_profile_id',
                'sessions.currency',
                'coaches.name'
            )->get(),
            'history' => $history->select([
                'settlements.id',
                'settlements.currency',
                'settlements.total_minor',
                'settlements.paid_on',
                'settlements.payment_reference',
                'coaches.name as coach_name',
            ])->latest('settlements.paid_on')
                ->paginate(30)
                ->withQueryString(),
        ];
    }
}
