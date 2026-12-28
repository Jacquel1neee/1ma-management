<?php

namespace App\Services;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyCoachingService
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    private function activeCoaches(
        int $organizationId
    ) {
        return OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query
                ->where('is_active', true)
                ->where('must_change_password', false)
                ->whereDoesntHave(
                    'roles',
                    fn ($role) => $role
                        ->where('name', 'developer')
                        ->where('guard_name', 'web')
                ))
            ->whereHas(
                'assignedRoles.role',
                fn ($query) => $query
                    ->where('name', 'coach')
                    ->where('guard_name', 'web')
            );
    }

    private function rateMinor(
        string $rate
    ): int {
        abort_unless(
            preg_match(
                '/\A\d{1,5}(?:\.\d{1,2})?\z/',
                $rate
            ) === 1,
            422
        );

        $parts = explode('.', $rate, 2);

        return ((int) $parts[0] * 100)
            + (int) str_pad(
                $parts[1] ?? '',
                2,
                '0'
            );
    }

    public function saveCoach(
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
                Organization $organization,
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
                    (int) $organization->id
                        === $organizationId,
                    409
                );

                $userId = (int) $data['user_id'];

                abort_unless(
                    $this->activeCoaches(
                        $organizationId
                    )->where(
                        'user_id',
                        $userId
                    )->exists(),
                    422
                );

                $profile = AcademyCoachProfile::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();

                $rate = $this->rateMinor(
                    (string) $data['rate']
                );

                $rateChanged = $profile === null
                    || $profile->rate_minor !== $rate
                    || $profile->currency
                        !== $organization->currency;

                $profile ??= new AcademyCoachProfile;

                $profile->forceFill([
                    'organization_id' => $organizationId,
                    'user_id' => $userId,
                    'grade' => $data['grade'] ?? null,
                    'rate_minor' => $rate,
                    'currency' => $organization->currency,
                    'is_active' => (bool) $data['is_active'],
                ])->saveOrFail();

                // General audit records intentionally
                // exclude confidential salary amounts.
                $this->audit->record(
                    module: 'coaching',
                    action: 'profile_saved',
                    actor: $fresh,
                    subject: $profile,
                    newValues: [
                        'coach_user_id' => $userId,
                        'grade' => $profile->grade,
                        'is_active' => $profile->is_active,
                        'rate_changed' => $rateChanged,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function schedule(
        Request $request,
        array $data,
        ?string $closureExceptionReason = null
    ): AcademyClassSession {
        [$actor, $organizationId] =
            $this->authorization->scheduler(
                $request,
                (int) $data['organization_id']
            );

        return $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $data,
                $organizationId,
                $closureExceptionReason
            ) {
                $this->authorization->scheduler(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $organization->id
                        === $organizationId,
                    409
                );

                $coach = AcademyCoachProfile::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->whereKey($data['coach_profile_id'])
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $this->activeCoaches(
                        $organizationId
                    )->where(
                        'user_id',
                        $coach->user_id
                    )->exists(),
                    422
                );

                $start = CarbonImmutable::createFromFormat(
                    '!Y-m-d\TH:i',
                    $data['starts_at'],
                    $organization->timezone
                );

                $end = CarbonImmutable::createFromFormat(
                    '!Y-m-d\TH:i',
                    $data['ends_at'],
                    $organization->timezone
                );

                abort_unless(
                    $start
                    && $end
                    && $start->format('Y-m-d\TH:i')
                        === $data['starts_at']
                    && $end->format('Y-m-d\TH:i')
                        === $data['ends_at']
                    && $end->greaterThan($start),
                    422
                );

                $hasClosure = DB::table('academy_closures')
                    ->where('organization_id', $organizationId)
                    ->where('is_active', true)
                    ->whereBetween('closure_date', [
                        $start->format('Y-m-d'),
                        $end->subSecond()->format('Y-m-d'),
                    ])->exists();

                if ($closureExceptionReason !== null) {
                    $closureExceptionReason = trim(
                        $closureExceptionReason
                    );

                    abort_unless(
                        $hasClosure
                        && $start->greaterThan(now())
                        && $closureExceptionReason !== ''
                        && mb_strlen($closureExceptionReason) <= 200,
                        422
                    );
                } else {
                    abort_if(
                        $hasClosure,
                        409,
                        'Class overlaps an academy closure.'
                    );
                }

                $startUtc = $start->utc()
                    ->format('Y-m-d H:i:s');

                $endUtc = $end->utc()
                    ->format('Y-m-d H:i:s');

                abort_if(
                    AcademyClassSession::query()
                        ->where(
                            'organization_id',
                            $organizationId
                        )
                        ->where(
                            'coach_profile_id',
                            $coach->id
                        )
                        ->where('status', 'scheduled')
                        ->where(
                            'starts_at_utc',
                            '<',
                            $endUtc
                        )
                        ->where(
                            'ends_at_utc',
                            '>',
                            $startUtc
                        )
                        ->exists(),
                    409,
                    'Coach has an overlapping class.'
                );

                $session = new AcademyClassSession;

                $session->forceFill([
                    'organization_id' => $organizationId,
                    'coach_profile_id' => $coach->id,
                    'title' => trim($data['title']),
                    'starts_at_utc' => $startUtc,
                    'ends_at_utc' => $endUtc,
                    'rate_snapshot_minor' => $coach->rate_minor,
                    'currency' => $coach->currency,
                    'status' => 'scheduled',
                    'created_by' => $fresh->id,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'coaching',
                    action: 'session_scheduled',
                    actor: $fresh,
                    subject: $session,
                    newValues: [
                        'coach_user_id' => $coach->user_id,
                        'session_id' => $session->id,
                        'status' => 'scheduled',
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                if ($closureExceptionReason !== null) {
                    $this->audit->record(
                        module: 'schedule_operations',
                        action: 'closure_exception_created',
                        actor: $fresh,
                        subject: $session,
                        newValues: [
                            'session_id' => $session->id,
                            'reason' => $closureExceptionReason,
                        ],
                        request: $request,
                        organizationId: $organizationId
                    );
                }

                return $session;
            }
        );
    }

    public function cancel(
        Request $request,
        int $sessionId,
        int $submittedOrganization,
        ?string $reason = null
    ): void {
        [$actor, $organizationId] =
            $this->authorization->scheduler(
                $request,
                $submittedOrganization
            );

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $sessionId,
                $organizationId,
                $reason
            ) {
                $this->authorization->scheduler(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $organization->id
                        === $organizationId,
                    409
                );

                $session = AcademyClassSession::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->whereKey($sessionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $session->status === 'scheduled',
                    409
                );

                abort_if(
                    DB::table('academy_teaching_records')
                        ->where('organization_id', $organizationId)
                        ->where('class_session_id', $sessionId)
                        ->exists(),
                    409,
                    'A class with a teaching record cannot be cancelled.'
                );

                abort_if(
                    DB::table('academy_student_attendance')
                        ->where('organization_id', $organizationId)
                        ->where('class_session_id', $sessionId)
                        ->exists(),
                    409,
                    'Class has student attendance history.'
                );

                $session->forceFill([
                    'status' => 'cancelled',
                    'cancelled_by' => $fresh->id,
                    'cancelled_at' => now(),
                    'cancellation_reason' => $reason === null
                            ? null
                            : trim($reason),
                ])->saveOrFail();

                $this->audit->record(
                    module: 'coaching',
                    action: 'session_cancelled',
                    actor: $fresh,
                    subject: $session,
                    newValues: [
                        'session_id' => $session->id,
                        'status' => 'cancelled',
                        'cancellation_reason' => $session->cancellation_reason,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function overview(
        Request $request
    ): array {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        $organization = Organization::query()
            ->whereKey($organizationId)
            ->where('is_active', true)
            ->firstOrFail();

        $profiles = collect();
        $candidates = collect();

        if ($role === 'owner') {
            $candidates = $this->activeCoaches(
                $organizationId
            )->with('user:id,name')
                ->get()
                ->map(fn ($membership) => [
                    'id' => $membership->user_id,
                    'name' => $membership->user->name,
                ]);

            $profiles = DB::table(
                'academy_coach_profiles as profiles'
            )->join(
                'users',
                'users.id',
                '=',
                'profiles.user_id'
            )->where(
                'profiles.organization_id',
                $organizationId
            )->select([
                'profiles.id',
                'profiles.user_id',
                'profiles.grade',
                'profiles.rate_minor',
                'profiles.currency',
                'profiles.is_active',
                'users.name',
            ])->orderBy('users.name')
                ->get();
        } elseif ($role === 'coach') {
            $profiles = DB::table(
                'academy_coach_profiles'
            )->where(
                'organization_id',
                $organizationId
            )->where(
                'user_id',
                $actor->id
            )->select([
                'id',
                'grade',
                'rate_minor',
                'currency',
                'is_active',
            ])->get();
        }

        $scheduleCoaches = collect();

        if (in_array($role, ['owner', 'admin'], true)) {
            $scheduleCoaches = DB::table(
                'academy_coach_profiles as profiles'
            )->join(
                'users',
                'users.id',
                '=',
                'profiles.user_id'
            )->where(
                'profiles.organization_id',
                $organizationId
            )->where(
                'profiles.is_active',
                true
            )->whereIn(
                'profiles.user_id',
                $this->activeCoaches(
                    $organizationId
                )->select('user_id')->toBase()
            )->select([
                'profiles.id',
                'users.name',
            ])->orderBy('users.name')
                ->get();
        }

        $sessions = DB::table(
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
        )->join(
            'users',
            'users.id',
            '=',
            'profiles.user_id'
        )->where(
            'sessions.organization_id',
            $organizationId
        )->select([
            'sessions.id',
            'sessions.title',
            'sessions.starts_at_utc',
            'sessions.ends_at_utc',
            'sessions.status',
            'sessions.cancellation_reason',
            'users.name as coach_name',
        ]);

        if ($role === 'coach') {
            $sessions->where(
                'profiles.user_id',
                $actor->id
            );
        }

        // Admin responses never select salary.
        if (in_array($role, ['owner', 'coach'], true)) {
            $sessions->addSelect([
                'sessions.rate_snapshot_minor',
                'sessions.currency',
            ]);
        }

        return [
            'academy' => $organization,
            'role' => $role,
            'profiles' => $profiles,
            'candidates' => $candidates,
            'scheduleCoaches' => $scheduleCoaches,
            'sessions' => $sessions
                ->orderByDesc('sessions.starts_at_utc')
                ->paginate(30),
        ];
    }
}
