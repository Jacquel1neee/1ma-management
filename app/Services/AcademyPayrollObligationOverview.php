<?php

namespace App\Services;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AcademyPayrollObligationOverview
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private AcademyOutgoingObligationService $obligations
    ) {}

    public function forMonth(
        Request $request,
        string $month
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

        foreach ([
            'academy_payroll_obligation_items',
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_outgoing_receipt_events',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                return [
                    'ready' => false,
                    'items' => null,
                ];
            }
        }

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->firstOrFail();

        $start = CarbonImmutable::createFromFormat(
            '!Y-m',
            $month,
            $academy->timezone
        );

        $end = $start->addMonth();

        $query = DB::table(
            'academy_outgoing_obligations as obligations'
        )->join(
            'users as recipients',
            'recipients.id',
            '=',
            'obligations.recipient_user_id'
        )->where(
            'obligations.organization_id',
            $organizationId
        )->where(
            'obligations.category',
            'payroll'
        )->whereExists(function ($query) use ($start, $end) {
            $query->selectRaw('1')
                ->from('academy_payroll_obligation_items as items')
                ->join(
                    'academy_class_sessions as sessions',
                    function ($join) {
                        $join->on(
                            'sessions.id',
                            '=',
                            'items.class_session_id'
                        )->on(
                            'sessions.organization_id',
                            '=',
                            'items.organization_id'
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
                )->whereColumn(
                    'items.organization_id',
                    'obligations.organization_id'
                )->whereColumn(
                    'items.obligation_id',
                    'obligations.id'
                )->whereColumn(
                    'profiles.user_id',
                    'obligations.recipient_user_id'
                )->where(
                    'sessions.starts_at_utc',
                    '>=',
                    $start->utc()->format('Y-m-d H:i:s')
                )->where(
                    'sessions.starts_at_utc',
                    '<',
                    $end->utc()->format('Y-m-d H:i:s')
                );
        });

        if ($role === 'coach') {
            $query->where(
                'obligations.recipient_user_id',
                $actor->id
            );
        }

        $items = $query
            ->orderByDesc('obligations.id')
            ->paginate(
                15,
                [
                    'obligations.id',
                    'obligations.obligation_number',
                    'obligations.currency',
                    'obligations.issued_on',
                    'recipients.name as recipient_name',
                ],
                'obligations_page'
            )->withQueryString();

        $items->through(function ($row) use (
            $request,
            $organizationId
        ) {
            $balance = $this->obligations->outstanding(
                $request,
                $organizationId,
                (int) $row->id
            );

            $row->total_minor = (int) $balance['total_minor'];
            $row->confirmed_minor = (int) $balance['confirmed_minor'];
            $row->outstanding_minor = (int) $balance['outstanding_minor'];

            $row->pending = DB::table(
                'academy_outgoing_submissions'
            )->where(
                'organization_id',
                $organizationId
            )->where(
                'obligation_id',
                $row->id
            )->where(
                'status',
                'pending'
            )->exists();

            $row->latest_submission_status = DB::table(
                'academy_outgoing_submissions'
            )->where(
                'organization_id',
                $organizationId
            )->where(
                'obligation_id',
                $row->id
            )->orderByDesc('id')
                ->value('status');

            $row->display_status = match (true) {
                $row->outstanding_minor === 0 => 'Paid',
                $row->pending => 'Awaiting receipt confirmation',
                $row->latest_submission_status === 'disputed' => 'Payment issue reported',
                $row->confirmed_minor > 0 => 'Partially paid',
                default => 'Awaiting payment',
            };

            return $row;
        });

        return [
            'ready' => true,
            'items' => $items,
        ];
    }

    /**
     * Read-only confirmed salary payment history.
     *
     * Month refers to the teaching obligation period,
     * not the date of the bank transfer.
     */
    public function confirmedHistory(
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

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->where('is_active', true)
            ->firstOrFail();

        foreach ([
            'academy_payroll_obligation_items',
            'academy_outgoing_obligations',
            'academy_outgoing_submissions',
            'academy_outgoing_payments',
            'academy_class_sessions',
            'academy_coach_profiles',
        ] as $table) {
            abort_unless(
                Schema::hasTable($table),
                503,
                'Salary history is unavailable.'
            );
        }

        $start = CarbonImmutable::createFromFormat(
            '!Y-m',
            $month,
            $academy->timezone
        );

        $end = $start->addMonth();

        $query = DB::table(
            'academy_outgoing_obligations as obligations'
        )->join(
            'users as recipients',
            'recipients.id',
            '=',
            'obligations.recipient_user_id'
        )->where(
            'obligations.organization_id',
            $organizationId
        )->where(
            'obligations.category',
            'payroll'
        )->whereExists(function ($query) use ($start, $end) {
            $query->selectRaw('1')
                ->from('academy_payroll_obligation_items as items')
                ->join(
                    'academy_class_sessions as sessions',
                    function ($join) {
                        $join->on(
                            'sessions.id',
                            '=',
                            'items.class_session_id'
                        )->on(
                            'sessions.organization_id',
                            '=',
                            'items.organization_id'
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
                )->whereColumn(
                    'items.organization_id',
                    'obligations.organization_id'
                )->whereColumn(
                    'items.obligation_id',
                    'obligations.id'
                )->whereColumn(
                    'profiles.user_id',
                    'obligations.recipient_user_id'
                )->where(
                    'sessions.starts_at_utc',
                    '>=',
                    $start->utc()->format('Y-m-d H:i:s')
                )->where(
                    'sessions.starts_at_utc',
                    '<',
                    $end->utc()->format('Y-m-d H:i:s')
                );
        });

        if ($role === 'coach') {
            $query->where(
                'obligations.recipient_user_id',
                $actor->id
            );
        }

        return $query
            ->join(
                'academy_outgoing_payments as payments',
                function ($join) {
                    $join->on(
                        'payments.organization_id',
                        '=',
                        'obligations.organization_id'
                    )->on(
                        'payments.obligation_id',
                        '=',
                        'obligations.id'
                    )->on(
                        'payments.currency',
                        '=',
                        'obligations.currency'
                    );
                }
            )
            ->join(
                'academy_outgoing_submissions as submissions',
                function ($join) {
                    $join->on(
                        'submissions.id',
                        '=',
                        'payments.submission_id'
                    )->on(
                        'submissions.organization_id',
                        '=',
                        'payments.organization_id'
                    )->on(
                        'submissions.obligation_id',
                        '=',
                        'payments.obligation_id'
                    )->on(
                        'submissions.currency',
                        '=',
                        'payments.currency'
                    )->on(
                        'submissions.recipient_user_id',
                        '=',
                        'obligations.recipient_user_id'
                    );
                }
            )
            ->where('submissions.status', 'confirmed')
            ->whereColumn(
                'payments.confirmed_by',
                'submissions.recipient_user_id'
            )
            ->whereColumn(
                'submissions.payer_user_id',
                '!=',
                'submissions.recipient_user_id'
            )
            ->where('payments.amount_minor', '>', 0)
            ->orderByDesc('payments.id')
            ->paginate(
                30,
                [
                    'payments.id',
                    'payments.obligation_id',
                    'payments.amount_minor',
                    'payments.currency',
                    'obligations.obligation_number',
                    'recipients.name as recipient_name',
                ],
                'confirmed_history_page'
            )->withQueryString();
    }
}
