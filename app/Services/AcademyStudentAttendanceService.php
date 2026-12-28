<?php

namespace App\Services;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\AcademyStudentAttendance;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyStudentAttendanceService
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    private function correctionDays(
        int $organizationId
    ): int {
        return (int) (
            DB::table('academy_attendance_policies')
                ->where('organization_id', $organizationId)
                ->value('correction_days') ?? 7
        );
    }

    private function session(
        int $organizationId,
        int $sessionId,
        User $actor,
        string $role,
        bool $lock = false
    ): AcademyClassSession {
        $query = AcademyClassSession::query()
            ->where('organization_id', $organizationId)
            ->whereKey($sessionId)
            ->select([
                'id',
                'organization_id',
                'coach_profile_id',
                'title',
                'starts_at_utc',
                'ends_at_utc',
                'status',
            ]);

        if ($lock) {
            $query->lockForUpdate();
        }

        $session = $query->firstOrFail();

        if ($role === 'coach') {
            abort_unless(
                AcademyCoachProfile::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($session->coach_profile_id)
                    ->where('user_id', $actor->id)
                    ->where('is_active', true)
                    ->exists(),
                403
            );
        }

        return $session;
    }

    public function savePolicy(
        Request $request,
        int $submittedOrganization,
        int $days
    ): void {
        [$actor, $organizationId] =
            $this->authorization->owner(
                $request,
                $submittedOrganization
            );

        abort_unless(
            $days >= 1 && $days <= 90,
            422
        );

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $organizationId,
                $days
            ) {
                $this->authorization->owner(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $organization->id === $organizationId,
                    403
                );

                $old = $this->correctionDays(
                    $organizationId
                );

                if ($old === $days) {
                    return;
                }

                $table = DB::table(
                    'academy_attendance_policies'
                );

                $existing = $table
                    ->where('organization_id', $organizationId)
                    ->first();

                if ($existing) {
                    $table->where('organization_id', $organizationId)
                        ->update([
                            'correction_days' => $days,
                            'updated_at' => now(),
                        ]);
                } else {
                    $table->insert([
                        'organization_id' => $organizationId,
                        'correction_days' => $days,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $this->audit->record(
                    module: 'student_attendance',
                    action: 'policy_updated',
                    actor: $fresh,
                    oldValues: [
                        'correction_days' => $old,
                    ],
                    newValues: [
                        'correction_days' => $days,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function saveBatch(
        Request $request,
        int $sessionId,
        int $submittedOrganization,
        array $studentIds,
        string $status,
        ?string $reason
    ): void {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            $organizationId === $submittedOrganization,
            403
        );

        abort_unless(
            in_array(
                $status,
                ['present', 'absent', 'late', 'void'],
                true
            ),
            422
        );

        $studentIds = array_values(
            array_unique(
                array_map('intval', $studentIds)
            )
        );

        abort_unless(
            count($studentIds) >= 1
            && count($studentIds) <= 100,
            422
        );

        $reason = trim($reason ?? '');

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $organizationId,
                $sessionId,
                $studentIds,
                $status,
                $reason
            ) {
                [, $currentId, $role] =
                    $this->authorization->context($request);

                abort_unless(
                    $currentId === $organizationId
                    && (int) $organization->id === $organizationId,
                    403
                );

                $session = $this->session(
                    $organizationId,
                    $sessionId,
                    $fresh,
                    $role,
                    true
                );

                abort_unless(
                    $session->status === 'scheduled',
                    409
                );

                $now = CarbonImmutable::now('UTC');

                $start = CarbonImmutable::parse(
                    $session->starts_at_utc,
                    'UTC'
                );

                $end = CarbonImmutable::parse(
                    $session->ends_at_utc,
                    'UTC'
                );

                abort_if(
                    $now->lessThan($start),
                    409,
                    'Class has not started.'
                );

                $deadline = $end->addDays(
                    $this->correctionDays($organizationId)
                );

                $expired = $now->greaterThan($deadline);

                abort_if(
                    $expired && $role !== 'owner',
                    403,
                    'Attendance correction window has expired.'
                );

                $students = Student::withTrashed()
                    ->forOrganization($organizationId)
                    ->whereIn('id', $studentIds)
                    ->select([
                        'id',
                        'status',
                        'deleted_at',
                    ])->get()
                    ->keyBy('id');

                // A mixed-tenant batch is rejected completely.
                abort_unless(
                    $students->count() === count($studentIds),
                    422,
                    'Invalid students in batch.'
                );

                $existing = AcademyStudentAttendance::query()
                    ->where('organization_id', $organizationId)
                    ->where('class_session_id', $sessionId)
                    ->whereIn('student_id', $studentIds)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('student_id');

                foreach ($studentIds as $studentId) {
                    $student = $students->get($studentId);

                    $record = $existing->get($studentId);

                    if ($record?->status === $status) {
                        continue;
                    }

                    abort_if(
                        $record === null
                        && (
                            $status === 'void'
                            || $student->status !== 'active'
                            || $student->deleted_at !== null
                        ),
                        422,
                        'New attendance requires an active student.'
                    );

                    $isCorrection = $record !== null
                        || $expired
                        || $now->greaterThan(
                            $end->addDay()
                        );

                    abort_if(
                        $isCorrection && $reason === '',
                        422,
                        'A correction reason is required.'
                    );

                    $oldStatus = $record?->status;

                    $record ??= new AcademyStudentAttendance;

                    $record->forceFill([
                        'organization_id' => $organizationId,
                        'class_session_id' => $sessionId,
                        'student_id' => $studentId,
                        'status' => $status,
                        'recorded_by' => $record->recorded_by ?? $fresh->id,
                        'updated_by' => $fresh->id,
                        'correction_reason' => $reason === '' ? null : $reason,
                    ])->saveOrFail();

                    $this->audit->record(
                        module: 'student_attendance',
                        action: $oldStatus === null
                            ? 'recorded'
                            : 'corrected',
                        actor: $fresh,
                        subject: $record,
                        oldValues: $oldStatus === null
                            ? []
                            : ['status' => $oldStatus],
                        newValues: [
                            'session_id' => $sessionId,
                            'student_id' => $studentId,
                            'status' => $status,
                            'reason' => $record->correction_reason,
                            'owner_override' => $expired,
                        ],
                        request: $request,
                        organizationId: $organizationId
                    );
                }
            }
        );
    }

    public function index(
        Request $request,
        ?string $month
    ): array {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->where('is_active', true)
            ->firstOrFail();

        $month ??= CarbonImmutable::now(
            $academy->timezone
        )->format('Y-m');

        $localStart = CarbonImmutable::createFromFormat(
            '!Y-m',
            $month,
            $academy->timezone
        );

        $start = $localStart->utc()
            ->format('Y-m-d H:i:s');

        $end = $localStart->addMonth()->utc()
            ->format('Y-m-d H:i:s');

        $query = DB::table(
            'academy_class_sessions as sessions'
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
        )->where(
            'sessions.organization_id',
            $organizationId
        )->where(
            'sessions.starts_at_utc',
            '>=',
            $start
        )->where(
            'sessions.starts_at_utc',
            '<',
            $end
        )->select([
            'sessions.id',
            'sessions.title',
            'sessions.starts_at_utc',
            'sessions.status',
        ]);

        if ($role === 'coach') {
            $query->where('profiles.user_id', $actor->id)
                ->where('profiles.is_active', true);
        }

        return [
            'academy' => $academy,
            'role' => $role,
            'month' => $month,
            'correctionDays' => $this->correctionDays($organizationId),
            'sessions' => $query
                ->latest('sessions.starts_at_utc')
                ->paginate(30)
                ->withQueryString(),
        ];
    }

    public function roster(
        Request $request,
        int $sessionId,
        ?string $search
    ): array {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        $session = $this->session(
            $organizationId,
            $sessionId,
            $actor,
            $role
        );

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->firstOrFail();

        // Preserve display of previous attendance even if a
        // student is subsequently withdrawn or soft-deleted.
        $query = Student::withTrashed()
            ->forOrganization($organizationId)
            ->where(function ($query) use (
                $organizationId,
                $sessionId
            ) {
                $query->where(function ($active) {
                    $active->where('status', 'active')
                        ->whereNull('deleted_at');
                })->orWhereExists(
                    DB::table('academy_student_attendance')
                        ->whereColumn('student_id', 'students.id')
                        ->where('organization_id', $organizationId)
                        ->where('class_session_id', $sessionId)
                );
            });

        $search = trim($search ?? '');

        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere(
                        'student_code',
                        'like',
                        "%{$search}%"
                    );
            });
        }

        $students = $query->select([
            'id',
            'name',
            'student_code',
            'status',
            'deleted_at',
        ])->orderBy('name')
            ->orderBy('id')
            ->paginate(100)
            ->withQueryString();

        $attendance = AcademyStudentAttendance::query()
            ->where('organization_id', $organizationId)
            ->where('class_session_id', $sessionId)
            ->whereIn(
                'student_id',
                $students->pluck('id')
            )->select([
                'student_id',
                'status',
                'correction_reason',
            ])->get()
            ->keyBy('student_id');

        $now = CarbonImmutable::now('UTC');

        $start = CarbonImmutable::parse(
            $session->starts_at_utc,
            'UTC'
        );

        $end = CarbonImmutable::parse(
            $session->ends_at_utc,
            'UTC'
        );

        $deadline = $end->addDays(
            $this->correctionDays($organizationId)
        );

        $canEdit = $session->status === 'scheduled'
            && $now->greaterThanOrEqualTo($start)
            && (
                $role === 'owner'
                || $now->lessThanOrEqualTo($deadline)
            );

        return [
            'academy' => $academy,
            'session' => $session,
            'role' => $role,
            'students' => $students,
            'attendance' => $attendance,
            'search' => $search,
            'deadline' => $deadline
                ->setTimezone($academy->timezone),
            'canEdit' => $canEdit,
            'ownerOverride' => $role === 'owner'
                && $now->greaterThan($deadline),
        ];
    }

    public function history(
        Request $request,
        int $studentId
    ): array {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->firstOrFail();

        $student = Student::withTrashed()
            ->forOrganization($organizationId)
            ->whereKey($studentId)
            ->firstOrFail([
                'id',
                'name',
                'student_code',
            ]);

        $query = DB::table(
            'academy_student_attendance as attendance'
        )->join(
            'academy_class_sessions as sessions',
            function ($join) {
                $join->on(
                    'sessions.id',
                    '=',
                    'attendance.class_session_id'
                )->on(
                    'sessions.organization_id',
                    '=',
                    'attendance.organization_id'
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
        )->where(
            'attendance.organization_id',
            $organizationId
        )->where(
            'attendance.student_id',
            $studentId
        );

        if ($role === 'coach') {
            $query->where('profiles.user_id', $actor->id);

            abort_unless(
                (clone $query)->exists(),
                404
            );
        }

        $counts = (clone $query)
            ->select('attendance.status')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('attendance.status')
            ->pluck('total', 'attendance.status');

        return [
            'academy' => $academy,
            'student' => $student,
            'counts' => $counts,
            'records' => $query->select([
                'sessions.title',
                'sessions.starts_at_utc',
                'attendance.status',
                'attendance.correction_reason',
            ])->latest('sessions.starts_at_utc')
                ->paginate(30),
        ];
    }
}
