<?php

namespace App\Services;

use App\Models\AcademyOutgoingObligation;
use App\Models\AcademyPayrollObligationItem;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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
            )->whereNull('items.id')
            ->when(
                Schema::hasTable(
                    'academy_payroll_obligation_items'
                ),
                fn ($builder) => $builder->whereNotExists(function ($query) {
                    $query->selectRaw('1')
                        ->from('academy_payroll_obligation_items as reserved')
                        ->whereColumn(
                            'reserved.organization_id',
                            'sessions.organization_id'
                        )->whereColumn(
                            'reserved.class_session_id',
                            'sessions.id'
                        );
                })
            );
    }

    public function generateObligation(
        Request $request,
        array $data
    ): int {
        $organizationId = (int) ($data['organization_id'] ?? 0);
        $coachProfileId = (int) ($data['coach_profile_id'] ?? 0);
        $month = (string) ($data['month'] ?? '');
        $currency = (string) ($data['currency'] ?? '');

        $authorization = app(AcademyOutgoingAuthorization::class);

        $authorization->owner($request, $organizationId);

        abort_unless(
            Schema::hasTable(
                'academy_payroll_obligation_items'
            ),
            503
        );

        abort_unless(
            $coachProfileId > 0
            && preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month)
            && preg_match('/\A[A-Z]{3}\z/', $currency),
            422
        );

        return $authorization->ownerWrite(
            $request,
            $organizationId,
            function (
                Organization $academy,
                User $fresh
            ) use (
                $request,
                $authorization,
                $organizationId,
                $coachProfileId,
                $month,
                $currency
            ) {
                app(AcademyEarnedPayrollBoundary::class)
                    ->assertLocked($organizationId);

                $profile = DB::table('academy_coach_profiles')
                    ->where('organization_id', $organizationId)
                    ->where('id', $coachProfileId)
                    ->lockForUpdate()
                    ->first();

                abort_unless($profile, 404);

                $recipientId = (int) $profile->user_id;

                abort_if(
                    $recipientId === (int) $fresh->id,
                    422,
                    'Self-payment is not supported.'
                );

                $authorization->eligibleRecipient(
                    $organizationId,
                    $recipientId
                );

                $eligible = app(AcademyEarnedPayrollCutoff::class)
                    ->restrictLocked(
                        $this->payable($academy, $month),
                        $organizationId
                    );

                $rows = $eligible
                    ->where(
                        'sessions.coach_profile_id',
                        $coachProfileId
                    )->where('sessions.currency', $currency)
                    ->get([
                        'sessions.id',
                        'sessions.rate_snapshot_minor',
                    ]);

                abort_if(
                    $rows->isEmpty(),
                    409,
                    'No approved unreserved classes.'
                );

                abort_unless(
                    $rows->pluck('id')->unique()->count()
                        === $rows->count(),
                    409
                );

                $total = (int) $rows->sum('rate_snapshot_minor');

                abort_unless(
                    $total > 0 && $total <= 99999999,
                    422
                );

                foreach ($rows as $row) {
                    abort_if(
                        (int) $row->rate_snapshot_minor < 0,
                        409
                    );
                }

                $obligation = new AcademyOutgoingObligation;

                $obligation->forceFill([
                    'organization_id' => $organizationId,
                    'recipient_user_id' => $recipientId,
                    'created_by' => $fresh->id,
                    'category' => 'payroll',
                    'description' => 'Teaching salary '.$month,
                    'obligation_number' => 'OUT-'.
                        Str::upper(
                            (string) Str::ulid()
                        ),
                    'currency' => $currency,
                    'total_minor' => $total,
                    'issued_on' => CarbonImmutable::now(
                        $academy->timezone
                    )->format('Y-m-d'),
                    'due_on' => null,
                    'status' => 'issued',
                ])->save();

                foreach ($rows as $row) {
                    $item = new AcademyPayrollObligationItem;

                    $item->forceFill([
                        'organization_id' => $organizationId,
                        'obligation_id' => $obligation->id,
                        'class_session_id' => $row->id,
                        'amount_minor' => $row->rate_snapshot_minor,
                    ])->save();
                }

                $this->audit->record(
                    module: 'outgoing_payments',
                    action: 'obligation_created',
                    actor: $fresh,
                    subject: $obligation,
                    newValues: [
                        'obligation_id' => $obligation->id,
                        'recipient_user_id' => $recipientId,
                        'category' => 'payroll',
                        'currency' => $currency,
                        'total_minor' => $total,
                        'status' => 'issued',
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return (int) $obligation->id;
            }
        );
    }

    public function settle(
        Request $request,
        array $data
    ): void {
        $this->generateObligation($request, $data);
    }

    /**
     * Read-only legacy settlement history.
     *
     * This method does not grant operational or settlement access.
     */
    public function legacyHistory(
        Request $request,
        string $month
    ): LengthAwarePaginator {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            in_array($role, ['owner', 'coach'], true),
            403
        );

        abort_unless(
            preg_match(
                '/\A[0-9]{4}-(0[1-9]|1[0-2])\z/',
                $month
            ),
            422
        );

        abort_unless(
            Organization::query()
                ->whereKey($organizationId)
                ->where('is_active', true)
                ->exists(),
            403
        );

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
            $history->where(
                'profiles.user_id',
                $actor->id
            );
        }

        return $history->select([
            'settlements.id',
            'settlements.currency',
            'settlements.total_minor',
            'settlements.paid_on',
            'settlements.payment_reference',
            'coaches.name as coach_name',
        ])->latest('settlements.paid_on')
            ->paginate(30)
            ->withQueryString();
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

        if (config('academy-modules.enforcement_enabled', false)) {
            app(AcademyModuleRuntime::class)->requireEnabled(
                (int) $organizationId,
                'payroll'
            );
        }

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->firstOrFail();

        $month ??= CarbonImmutable::now(
            $academy->timezone
        )->format('Y-m');

        $unpaid = $this->payable($academy, $month);

        if ($role === 'coach') {
            $unpaid->where(
                'profiles.user_id',
                $actor->id
            );

        }

        return [
            'academy' => $academy,
            'payrollObligations' => app(
                AcademyPayrollObligationOverview::class
            )->forMonth($request, $month),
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
            'history' => $this->legacyHistory(
                $request,
                $month
            ),
        ];
    }
}
