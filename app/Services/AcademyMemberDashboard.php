<?php

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademyMemberDashboard
{
    public function __construct(
        private OrganizationWriteTransaction $transactions,
        private OrganizationAuthorization $permissions,
        private AcademyGradingGuardianAccess $guardians
    ) {}

    public function read(Request $request): ?array
    {
        $actor = $request->user();

        if (
            ! config('organization.authorization_enabled', false)
            || ! $actor
            || ! $request->hasSession()
            || $request->session()->exists(config('platform.session_key'))
            || ! $actor->is_active
            || $actor->must_change_password
            || $actor->isDeveloper()
        ) {
            return null;
        }

        $role = $request->attributes->get('active_role');

        if (
            ! in_array($role, ['parent', 'student'], true)
            || ! $request->attributes->get('organization_id')
            || $this->permissions->role(
                $actor,
                $request->session()
            ) !== $role
        ) {
            return null;
        }

        $input = $request->validate([
            'child' => ['sometimes', 'integer', 'min:1'],
            'month' => ['sometimes', 'date_format:Y-m'],
        ]);

        return $this->transactions->run(
            $actor,
            function ($organization, $fresh) use (
                $request,
                $actor,
                $role,
                $input
            ) {
                $org = (int) $organization->id;

                abort_unless(
                    (int) $fresh->id === (int) $actor->id
                    && $request->attributes->get('organization_id') === $org
                    && ! $fresh->isDeveloper()
                    && $this->permissions->role(
                        $fresh,
                        $request->session()
                    ) === $role,
                    403
                );

                $permission = $role === 'parent'
                    ? 'family.view-own'
                    : 'profile.view-own';

                if (! $this->permissions->allows(
                    $fresh,
                    $request->session(),
                    $permission
                )) {
                    return null;
                }

                $visibility = app(AcademyModuleVisibility::class);

                if (
                    ! $visibility->module($request, 'member_portal')
                    || ! $visibility->module($request, 'students')
                ) {
                    return null;
                }

                $students = collect();

                if ($role === 'parent') {
                    $ids = DB::table('guardian_student as link')
                        ->join('guardians as g', function ($join) {
                            $join->on('g.id', '=', 'link.guardian_id')
                                ->on(
                                    'g.organization_id',
                                    '=',
                                    'link.organization_id'
                                );
                        })
                        ->join('students as s', function ($join) {
                            $join->on('s.id', '=', 'link.student_id')
                                ->on(
                                    's.organization_id',
                                    '=',
                                    'link.organization_id'
                                );
                        })
                        ->where('link.organization_id', $org)
                        ->where('g.user_id', $fresh->id)
                        ->where('g.is_active', true)
                        ->where('link.portal_access_enabled', true)
                        ->where('s.status', 'active')
                        ->whereNull('s.deleted_at')
                        ->orderBy('s.id')
                        ->pluck('s.id')
                        ->unique();

                    foreach ($ids as $id) {
                        $student = $this->guardians->requireLinkedStudent(
                            $fresh,
                            $org,
                            (int) $id
                        );

                        $students->put((int) $id, $student);
                    }
                } else {
                    $student = Student::query()
                        ->where('organization_id', $org)
                        ->where('user_id', $fresh->id)
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->first();

                    if ($student) {
                        $students->put((int) $student->id, $student);
                    }
                }

                if (isset($input['child'])) {
                    abort_unless(
                        $students->has((int) $input['child']),
                        404
                    );
                }

                if ($students->isEmpty()) {
                    return [
                        'role' => $role,
                        'students' => [],
                        'selected' => null,
                    ];
                }

                $selectedId = isset($input['child'])
                    ? (int) $input['child']
                    : (int) $students->keys()->first();

                $selected = $students->get($selectedId);

                $timezone = $organization->timezone
                    ?: 'Asia/Kuala_Lumpur';

                $now = CarbonImmutable::now($timezone);
                $current = $now->startOfMonth();

                $months = [];

                for ($i = 0; $i < 12; $i++) {
                    $month = $current->subMonths($i);

                    $months[$month->format('Y-m')] =
                        $month->format('F Y');
                }

                $monthKey = $input['month']
                    ?? $current->format('Y-m');

                abort_unless(isset($months[$monthKey]), 404);

                $begin = CarbonImmutable::createFromFormat(
                    '!Y-m',
                    $monthKey,
                    $timezone
                );

                $end = $begin->addMonth();

                $available = $visibility->module(
                    $request,
                    'attendance'
                ) && Schema::hasTable(
                    'academy_student_attendance'
                ) && Schema::hasTable('academy_class_sessions');

                $records = collect();

                if ($available) {
                    $records = DB::table(
                        'academy_student_attendance as a'
                    )
                        ->join('academy_class_sessions as c', function ($join) {
                            $join->on('c.id', '=', 'a.class_session_id')
                                ->on(
                                    'c.organization_id',
                                    '=',
                                    'a.organization_id'
                                );
                        })
                        ->where('a.organization_id', $org)
                        ->where('c.organization_id', $org)
                        ->where('a.student_id', $selectedId)
                        ->whereIn('a.status', [
                            'present',
                            'late',
                            'absent',
                        ])
                        ->whereIn('c.status', [
                            'scheduled',
                            'completed',
                        ])
                        ->whereNull('c.cancelled_at')
                        ->where(
                            'c.starts_at_utc',
                            '>=',
                            $begin->utc()->toDateTimeString()
                        )
                        ->where(
                            'c.starts_at_utc',
                            '<',
                            $end->utc()->toDateTimeString()
                        )
                        ->where(
                            'c.ends_at_utc',
                            '<=',
                            $now->utc()->toDateTimeString()
                        )
                        ->orderByDesc('c.starts_at_utc')
                        ->orderByDesc('c.id')
                        ->get([
                            'c.title',
                            'c.starts_at_utc',
                            'a.status',
                        ])
                        ->map(function ($record) use ($timezone) {
                            $date = CarbonImmutable::parse(
                                $record->starts_at_utc,
                                'UTC'
                            )->setTimezone($timezone);

                            return [
                                'title' => $record->title,
                                'date' => $date->format('d M Y'),
                                'time' => $date->format('g:i A'),
                                'status' => $record->status,
                            ];
                        });
                }

                $present = $records->where('status', 'present')->count();
                $late = $records->where('status', 'late')->count();
                $absent = $records->where('status', 'absent')->count();

                $total = $records->count();

                $belts = config('academy.belts', []);

                return [
                    'role' => $role,

                    'students' => $students->map(
                        fn ($student) => [
                            'id' => (int) $student->id,
                            'name' => $student->name,
                            'code' => $student->student_code,
                        ]
                    )->values()->all(),

                    'selected' => [
                        'id' => $selectedId,
                        'name' => $selected->name,
                        'code' => $selected->student_code,
                        'belt' => $belts[$selected->belt_rank]['en']
                            ?? 'Not assigned',
                        'belt_zh' => $belts[$selected->belt_rank]['zh']
                            ?? '尚未设置',
                        'dan' => $selected->dan,
                        'joined' => $selected->joined_at?->format('d M Y'),
                    ],

                    'billing' => $this->memberBilling(
                        $request,
                        $fresh,
                        $org,
                        $selectedId,
                        $role,
                        $now
                    ),

                    'member_notices' => $this->memberNotices(
                        $request,
                        $fresh,
                        $org,
                        $selectedId,
                        $role
                    ),

                    'achievements' => $this->memberAchievements(
                        $request,
                        $fresh,
                        $org,
                        $selectedId,
                        $role,
                        $timezone
                    ),

                    'attendance' => [
                        'available' => $available,
                        'month' => $monthKey,
                        'months' => $months,
                        'timezone' => $timezone,
                        'present' => $present,
                        'late' => $late,
                        'absent' => $absent,
                        'attended' => $present + $late,
                        'total' => $total,
                        'rate' => $total > 0
                            ? (int) round(($present + $late) * 100 / $total)
                            : null,
                        'records' => $records->values()->all(),
                    ],
                ];
            }
        );
    }

    private function memberBilling(
        Request $request,
        User $actor,
        int $org,
        int $studentId,
        string $role,
        CarbonImmutable $now
    ): ?array {
        $visibility = app(AcademyModuleVisibility::class);

        $membershipEnabled = $visibility->module(
            $request,
            'membership'
        );

        $financeEnabled = $visibility->module(
            $request,
            'finance'
        );

        $membershipAvailable = Schema::hasTable(
            'academy_student_memberships'
        ) && Schema::hasTable('academy_membership_plans');

        if (
            ! config('academy-modules.enforcement_enabled', false)
            && ! $membershipAvailable
        ) {
            return null;
        }

        if (! $membershipEnabled && ! $financeEnabled) {
            return null;
        }

        $membership = null;

        if ($membershipEnabled && $membershipAvailable) {
            $membership = DB::table('academy_student_memberships as m')
                ->join('academy_membership_plans as p', function ($join) {
                    $join->on('p.id', '=', 'm.plan_id')
                        ->on('p.organization_id', '=', 'm.organization_id');
                })
                ->where('m.organization_id', $org)
                ->where('m.student_id', $studentId)
                ->first([
                    'm.id',
                    'm.status',
                    'm.starts_on',
                    'm.ends_on',
                    'm.next_billing_on',
                    'm.monthly_fee_minor',
                    'm.currency',
                    'p.name as plan_name',
                ]);
        }

        $financeAllowed = $financeEnabled
            && $role === 'parent'
            && (app(AcademyModuleVisibility::class)->module($request, 'finance') && $this->permissions->allows(
                $actor,
                $request->session(),
                'payments.submit'
            ));

        $today = $now->toDateString();

        $result = [
            'membership' => null,
            'finance_allowed' => $financeAllowed,
            'finance_available' => false,
            'invoices' => [],
            'outstanding_minor' => 0,
            'overdue_minor' => 0,
            'pending_count' => 0,
        ];

        if ($membership) {
            $status = $membership->status;

            if ($status === 'active') {
                if ($membership->starts_on > $today) {
                    $status = 'upcoming';
                } elseif (
                    $membership->ends_on !== null
                    && $membership->ends_on < $today
                ) {
                    $status = 'expired';
                }
            }

            $result['membership'] = [
                'name' => $membership->plan_name,
                'status' => $status,
                'starts_on' => $membership->starts_on,
                'ends_on' => $membership->ends_on,
            ];

            if ($financeAllowed) {
                $result['membership']['next_billing_on'] =
                    $membership->next_billing_on;

                $result['membership']['monthly_fee_minor'] =
                    $membership->currency === 'MYR'
                        ? (int) $membership->monthly_fee_minor
                        : null;
            }
        }

        if (! $financeAllowed) {
            return $result;
        }

        foreach ([
            'academy_invoices',
            'academy_payment_authorizations',
            'academy_payment_submissions',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
            'academy_payments',
            'receiving_bank_accounts',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                return $result;
            }
        }

        $result['finance_available'] = true;

        $grants = DB::table('academy_payment_authorizations as a')
            ->join('organizations as o', 'o.id', '=', 'a.organization_id')
            ->join('academy_invoices as i', function ($join) {
                $join->on('i.id', '=', 'a.invoice_id')
                    ->on('i.organization_id', '=', 'a.organization_id');
            })
            ->join('receiving_bank_accounts as b', function ($join) {
                $join->on('b.id', '=', 'a.receiving_bank_account_id')
                    ->on('b.organization_id', '=', 'a.organization_id');
            })
            ->join('users as recipient', 'recipient.id', '=', 'a.recipient_user_id')
            ->where('a.payer_user_id', $actor->id)
            ->where('a.recipient_user_id', '!=', $actor->id)
            ->where('a.is_active', true)
            ->whereNull('a.revoked_at_utc')
            ->where('a.expires_at_utc', '>', now('UTC'))
            ->where('o.is_active', true)
            ->where('b.is_active', true)
            ->whereNull('b.recipient_user_id')
            ->where('recipient.is_active', true)
            ->where('recipient.must_change_password', false)
            ->whereIn('i.status', ['issued', 'partial'])
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('organization_memberships as m')
                    ->join('organization_user_roles as ur', 'ur.membership_id', '=', 'm.id')
                    ->join('roles as r', 'r.id', '=', 'ur.role_id')
                    ->whereColumn('m.organization_id', 'a.organization_id')
                    ->whereColumn('m.user_id', 'a.recipient_user_id')
                    ->where('m.is_active', true)
                    ->where('r.name', 'owner')
                    ->where('r.guard_name', 'web');
            })
            ->where('a.organization_id', $org)
            ->where('i.organization_id', $org)
            ->where('i.student_id', $studentId)
            ->where('i.currency', 'MYR')
            ->where('i.total_minor', '>', 0)
            ->orderBy('i.due_on')
            ->orderByDesc('a.id')
            ->get([
                'a.id as authorization_id',
                'i.id as invoice_id',
                'i.invoice_number',
                'i.total_minor',
                'i.due_on',
                'i.status',
            ]);

        $seen = [];

        foreach ($grants as $grant) {
            $invoice = (int) $grant->invoice_id;

            if (isset($seen[$invoice])) {
                continue;
            }

            try {
                $resolved = app(
                    AcademyPaymentPayerAuthorization::class
                )->resolve(
                    $org,
                    (int) $grant->authorization_id,
                    $actor
                );
            } catch (HttpExceptionInterface $exception) {
                if (
                    in_array(
                        $exception->getStatusCode(),
                        [403, 404, 409],
                        true
                    )
                ) {
                    continue;
                }

                throw $exception;
            }

            if (
                (int) $resolved->invoice_id !== $invoice
                || (int) $resolved->organization_id !== $org
                || (int) $resolved->payer_user_id !== (int) $actor->id
            ) {
                continue;
            }

            $seen[$invoice] = true;

            $received = (int) DB::table(
                'academy_payment_allocations as al'
            )
                ->join('academy_payments as p', function ($join) {
                    $join->on('p.id', '=', 'al.payment_id')
                        ->on(
                            'p.organization_id',
                            '=',
                            'al.organization_id'
                        );
                })
                ->join('academy_payment_submissions as s', function ($join) {
                    $join->on('s.id', '=', 'p.submission_id')
                        ->on('s.organization_id', '=', 'p.organization_id')
                        ->on('s.invoice_id', '=', 'al.invoice_id');
                })
                ->where('al.organization_id', $org)
                ->where('al.invoice_id', $invoice)
                ->where('s.status', 'confirmed')
                ->where('p.currency', 'MYR')
                ->where('s.currency', 'MYR')
                ->whereNotNull('s.reviewed_at_utc')
                ->whereColumn('s.reviewed_by', 'p.confirmed_by')
                ->whereColumn('s.recipient_user_id', 'p.confirmed_by')
                ->whereColumn('s.submitted_by', '<>', 's.recipient_user_id')
                ->whereColumn('s.actual_received_minor', 'p.amount_minor')
                ->whereExists(function ($query) use ($org) {
                    $query->selectRaw('1')
                        ->from('academy_payment_receipt_events as e')
                        ->where('e.organization_id', $org)
                        ->whereColumn('e.submission_id', 's.id')
                        ->whereColumn('e.actor_id', 'p.confirmed_by')
                        ->where('e.event_type', 'receipt_confirmed')
                        ->where('e.new_status', 'confirmed')
                        ->whereColumn(
                            'e.actual_received_minor',
                            'p.amount_minor'
                        );
                })
                ->sum('al.amount_minor');

            $total = (int) $grant->total_minor;

            if (
                $received < 0
                || $received >= $total
                || ($grant->status === 'partial' && $received === 0)
            ) {
                continue;
            }

            $remaining = $total - $received;

            $pending = DB::table('academy_payment_submissions')
                ->where('organization_id', $org)
                ->where('invoice_id', $invoice)
                ->where('status', 'pending')
                ->exists();

            $latest = DB::table('academy_payment_submissions')
                ->where('organization_id', $org)
                ->where('invoice_id', $invoice)
                ->where('submitted_by', $actor->id)
                ->orderByDesc('id')
                ->value('status');

            $overdue = $grant->due_on < $today;

            $status = match (true) {
                $pending => 'pending',
                $latest === 'disputed' => 'disputed',
                $received > 0 => 'partial',
                $overdue => 'overdue',
                default => 'outstanding',
            };

            $result['invoices'][] = [
                'number' => $grant->invoice_number,
                'due_on' => $grant->due_on,
                'total_minor' => $total,
                'received_minor' => $received,
                'remaining_minor' => $remaining,
                'status' => $status,
                'overdue' => $overdue,
            ];

            $result['outstanding_minor'] += $remaining;

            if ($overdue) {
                $result['overdue_minor'] += $remaining;
            }

            if ($pending) {
                $result['pending_count']++;
            }
        }

        return $result;
    }

    private function memberRankLabel(string $rank, int $dan): array
    {
        $belts = config('academy.belts', []);

        $belt = $belts[$rank] ?? [
            'en' => 'Unassigned',
            'zh' => '未设置',
        ];

        return [
            'en' => $belt['en'].(
                $rank === 'black' && $dan > 0
                    ? ' · '.$dan.' Dan'
                    : ''
            ),
            'zh' => $belt['zh'].(
                $rank === 'black' && $dan > 0
                    ? ' · '.$dan.'段'
                    : ''
            ),
        ];
    }

    private function memberAchievements(
        Request $request,
        User $actor,
        int $org,
        int $studentId,
        string $role,
        string $timezone
    ): array {
        $result = [
            'grading_enabled' => false,
            'competitions_enabled' => false,
            'promotions' => [],
            'examinations' => [],
            'results' => [],
            'medals' => [
                'gold' => 0,
                'silver' => 0,
                'bronze' => 0,
                'total' => 0,
            ],
        ];

        $gradingEnabled = config('grading.parent_enabled', false)
            && config('grading.workflow_enabled', false)
            && (app(AcademyModuleVisibility::class)->module($request, 'grading') && $this->permissions->allows(
                $actor,
                $request->session(),
                'grading.view'
            ))
            && Schema::hasTable('academy_grading_events')
            && Schema::hasTable('academy_grading_applications')
            && Schema::hasTable('academy_belt_promotions');

        if ($gradingEnabled) {
            $result['grading_enabled'] = true;

            $promotions = DB::table('academy_belt_promotions as bp')
                ->join('academy_grading_applications as ga', function ($join) {
                    $join->on('ga.id', '=', 'bp.grading_application_id')
                        ->on('ga.organization_id', '=', 'bp.organization_id')
                        ->on('ga.student_id', '=', 'bp.student_id');
                })
                ->join('academy_grading_events as ge', function ($join) {
                    $join->on('ge.id', '=', 'ga.grading_event_id')
                        ->on('ge.organization_id', '=', 'ga.organization_id');
                })
                ->where('bp.organization_id', $org)
                ->where('bp.student_id', $studentId)
                ->where('ga.result', 'passed')
                ->orderByDesc('bp.promoted_at')
                ->orderByDesc('bp.id')
                ->get([
                    'bp.from_belt_rank',
                    'bp.from_dan',
                    'bp.to_belt_rank',
                    'bp.to_dan',
                    'bp.promoted_at',
                    'ge.title',
                ]);

            foreach ($promotions as $promotion) {
                $result['promotions'][] = [
                    'event' => $promotion->title,
                    'from' => $this->memberRankLabel(
                        $promotion->from_belt_rank,
                        (int) $promotion->from_dan
                    ),
                    'to' => $this->memberRankLabel(
                        $promotion->to_belt_rank,
                        (int) $promotion->to_dan
                    ),
                    'date' => CarbonImmutable::parse(
                        $promotion->promoted_at,
                        'UTC'
                    )->setTimezone($timezone)->format('d M Y'),
                ];
            }

            $applications = DB::table('academy_grading_applications as ga')
                ->join('academy_grading_events as ge', function ($join) {
                    $join->on('ge.id', '=', 'ga.grading_event_id')
                        ->on('ge.organization_id', '=', 'ga.organization_id');
                })
                ->where('ga.organization_id', $org)
                ->where('ga.student_id', $studentId)
                ->where('ge.status', '!=', 'draft')
                ->when($role === 'parent', function ($query) use (
                    $actor,
                    $org
                ) {
                    $query->where('ga.submitted_by', $actor->id)
                        ->whereExists(function ($linked) use ($actor, $org) {
                            $linked->selectRaw('1')
                                ->from('guardians as g')
                                ->join('guardian_student as gs', function ($join) {
                                    $join->on('gs.guardian_id', '=', 'g.id')
                                        ->on('gs.organization_id', '=', 'g.organization_id');
                                })
                                ->where('g.organization_id', $org)
                                ->where('g.user_id', $actor->id)
                                ->where('g.is_active', true)
                                ->where('gs.portal_access_enabled', true)
                                ->whereColumn('g.id', 'ga.guardian_id')
                                ->whereColumn('gs.student_id', 'ga.student_id');
                        });
                })
                ->when($role === 'student', function ($query) {
                    $query->whereNotNull('ga.result_recorded_at')
                        ->whereIn('ga.result', [
                            'passed', 'failed', 'absent',
                        ]);
                })
                ->orderByDesc('ge.starts_at_utc')
                ->orderByDesc('ga.id')
                ->get([
                    'ge.title',
                    'ge.starts_at_utc',
                    'ga.status',
                    'ga.result',
                    'ga.result_recorded_at',
                    'ga.to_belt_rank',
                    'ga.to_dan',
                ]);

            foreach ($applications as $application) {
                $result['examinations'][] = [
                    'title' => $application->title,
                    'date' => CarbonImmutable::parse(
                        $application->starts_at_utc,
                        'UTC'
                    )->setTimezone($timezone)->format('d M Y'),
                    'target' => $this->memberRankLabel(
                        $application->to_belt_rank,
                        (int) $application->to_dan
                    ),
                    'status' => $application->status,
                    'result' => $application->result_recorded_at
                        ? $application->result
                        : null,
                ];
            }
        }

        $competitionsEnabled =
            config('competitions.registration_enabled', false)
            && config('competitions.results_enabled', false)
            && (app(AcademyModuleVisibility::class)->module($request, 'competitions') && $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.view'
            ))
            && Schema::hasTable('academy_competition_results');

        if (! $competitionsEnabled) {
            return $result;
        }

        $result['competitions_enabled'] = true;

        $individual = DB::table('academy_competition_results')
            ->where('organization_id', $org)
            ->where('student_id', $studentId)
            ->orderByDesc('competition_date')
            ->orderByDesc('id')
            ->get([
                'competition_title',
                'competition_date',
                'discipline',
                'division_name',
                'result',
            ]);

        $entries = $individual->map(
            fn ($row) => [
                'title' => $row->competition_title,
                'date' => $row->competition_date,
                'discipline' => $row->discipline,
                'division' => $row->division_name,
                'result' => $row->result,
                'team' => false,
            ]
        );

        if (
            config('competitions.teams_enabled', false)
            && Schema::hasTable('academy_competition_team_results')
            && Schema::hasTable('academy_competition_team_result_members')
        ) {
            $teams = DB::table(
                'academy_competition_team_result_members as rm'
            )
                ->join('academy_competition_team_results as tr', function ($join) {
                    $join->on('tr.id', '=', 'rm.team_result_id')
                        ->on('tr.organization_id', '=', 'rm.organization_id')
                        ->on('tr.team_id', '=', 'rm.team_id');
                })
                ->where('rm.organization_id', $org)
                ->where('rm.student_id', $studentId)
                ->where('tr.organization_id', $org)
                ->orderByDesc('tr.competition_date')
                ->orderByDesc('tr.id')
                ->get([
                    'tr.id',
                    'tr.competition_title',
                    'tr.competition_date',
                    'tr.discipline',
                    'tr.division_name',
                    'tr.result',
                ])
                ->unique('id');

            foreach ($teams as $team) {
                $entries->push([
                    'title' => $team->competition_title,
                    'date' => $team->competition_date,
                    'discipline' => $team->discipline,
                    'division' => $team->division_name,
                    'result' => $team->result,
                    'team' => true,
                ]);
            }
        }

        $disciplines = config('competitions.disciplines', []);
        $outcomes = config('competitions.results', []);

        foreach ($entries->sortByDesc('date')->values() as $entry) {
            $outcome = $entry['result'];

            if (in_array($outcome, ['gold', 'silver', 'bronze'], true)) {
                $result['medals'][$outcome]++;
                $result['medals']['total']++;
            }

            $result['results'][] = [
                'title' => $entry['title'],
                'date' => CarbonImmutable::parse(
                    $entry['date']
                )->format('d M Y'),
                'discipline' => $disciplines[$entry['discipline']] ?? [
                    'en' => 'Other event',
                    'zh' => '其他项目',
                ],
                'division' => $entry['division'],
                'result' => $outcomes[$outcome] ?? [
                    'en' => 'Recorded',
                    'zh' => '已记录',
                ],
                'medal' => in_array(
                    $outcome,
                    ['gold', 'silver', 'bronze'],
                    true
                ) ? $outcome : null,
                'team' => $entry['team'],
            ];
        }

        return $result;
    }

    private function memberNotices(
        Request $request,
        User $actor,
        int $org,
        int $studentId,
        string $role
    ): array {
        if (
            $role !== 'parent'
            || ! Schema::hasTable('academy_notifications')
            || ! Schema::hasTable('academy_payment_submissions')
            || ! Schema::hasTable('academy_payment_receipt_events')
        ) {
            return [];
        }

        $items = [];

        if (
            config('grading.parent_enabled', false)
            && config('grading.workflow_enabled', false)
            && Schema::hasTable('academy_grading_applications')
            && Route::has(
                'academy.grading.parent'
            )
            && (app(AcademyModuleVisibility::class)->module($request, 'grading') && $this->permissions->allows(
                $actor,
                $request->session(),
                'grading.view'
            ))
        ) {
            $items['grading'] = app(
                AcademyGradingParentPortal::class
            )->unreadForMemberStudent(
                $request,
                $org,
                $studentId
            );
        }

        if (
            config('competitions.registration_enabled', false)
            && Schema::hasTable('academy_competition_registrations')
            && Route::has(
                'academy.competitions.payments.index'
            )
            && (app(AcademyModuleVisibility::class)->module($request, 'competitions') && $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.view'
            ))
        ) {
            $items['competitions'] = app(
                AcademyCompetitionParentPortal::class
            )->unreadForMemberStudent(
                $request,
                $org,
                $studentId
            );
        }

        if (
            array_key_exists('competitions', $items)
            && config('competitions.teams_enabled', false)
            && Schema::hasTable('academy_competition_teams')
            && Schema::hasTable('academy_competition_team_members')
            && Schema::hasTable('academy_competition_team_result_members')
            && Schema::hasTable('academy_competition_divisions')
            && Schema::hasTable('academy_competitions')
        ) {
            $items['teams'] = app(
                AcademyCompetitionTeamPortal::class
            )->unreadForMemberStudent(
                $request,
                $org,
                $studentId
            );
        }

        return $items;
    }
}
