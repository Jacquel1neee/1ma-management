<?php

namespace App\Services;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionDivision;
use App\Models\AcademyCompetitionRegistration;
use App\Models\AcademyCompetitionResult;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AcademyCompetitionRegistrationService
{
    public function __construct(
        private OrganizationAuthorization $permissions,
        private OrganizationStaffAuthorization $organizations,
        private OrganizationWriteTransaction $transactions,
        private AcademyGradingGuardianAccess $guardians,
        private AcademyCompetitionEligibility $eligibility,
        private AuditLogService $audit
    ) {}

    private function context(
        Request $request,
        int $organizationId,
        array $roles,
        string $permission
    ): array {
        abort_unless(
            config('competitions.registration_enabled', false),
            404
        );

        $actor = $request->user();

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && $actor instanceof User
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->attributes->get('organization_id')
                === $organizationId,
            403
        );

        $fresh = User::query()->find($actor->getKey());

        abort_unless(
            $fresh
            && $fresh->is_active
            && ! $fresh->must_change_password
            && ! $fresh->isDeveloper()
            && $this->organizations->organizationId($fresh)
                === $organizationId,
            403
        );

        $role = $this->permissions->role(
            $fresh,
            $request->session()
        );

        abort_unless(
            in_array($role, $roles, true)
            && $request->attributes->get('active_role') === $role
            && $this->permissions->allows(
                $fresh,
                $request->session(),
                $permission
            ),
            403
        );

        return [$fresh, $role];
    }

    private function write(
        Request $request,
        int $organizationId,
        array $roles,
        string $permission,
        Closure $operation
    ): mixed {
        [$actor, $role] = $this->context(
            $request,
            $organizationId,
            $roles,
            $permission
        );

        return $this->transactions->run(
            $actor,
            function ($organization, $freshActor) use (
                $request,
                $organizationId,
                $roles,
                $permission,
                $operation,
                $role
            ) {
                [$current, $freshRole] = $this->context(
                    $request,
                    $organizationId,
                    $roles,
                    $permission
                );

                abort_unless(
                    (int) $organization->id === $organizationId
                    && $current->getKey() === $freshActor->getKey()
                    && $freshRole === $role,
                    403
                );

                return $operation($freshActor, $freshRole);
            }
        );
    }

    private function registration(
        int $organizationId,
        int $registrationId
    ): AcademyCompetitionRegistration {
        return AcademyCompetitionRegistration::query()
            ->where('organization_id', $organizationId)
            ->whereKey($registrationId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function eventAndDivision(
        int $organizationId,
        int $competitionId,
        int $divisionId
    ): array {
        $competition = AcademyCompetition::query()
            ->where('organization_id', $organizationId)
            ->whereKey($competitionId)
            ->lockForUpdate()
            ->firstOrFail();

        $division = AcademyCompetitionDivision::query()
            ->where('organization_id', $organizationId)
            ->where('competition_id', $competitionId)
            ->whereKey($divisionId)
            ->lockForUpdate()
            ->firstOrFail();

        return [$competition, $division];
    }

    private function auditRegistration(
        Request $request,
        User $actor,
        AcademyCompetitionRegistration $registration,
        string $action,
        array $old = []
    ): void {
        $this->audit->record(
            module: 'competitions',
            action: $action,
            actor: $actor,
            subject: $registration,
            oldValues: $old,
            newValues: [
                'registration_id' => $registration->id,
                'competition_id' => $registration->competition_id,
                'division_id' => $registration->division_id,
                'student_id' => $registration->student_id,
                'guardian_id' => $registration->guardian_id,
                'submitted_by' => $registration->submitted_by,
                'status' => $registration->status,
                'assigned_coach_profile_id' => $registration->assigned_coach_profile_id,
                'reviewed_by' => $registration->reviewed_by,
                'reviewed_at' => $registration->reviewed_at,
            ],
            request: $request,
            organizationId: (int) $registration->organization_id
        );
    }

    public function submit(
        Request $request,
        int $organizationId,
        int $competitionId,
        int $divisionId,
        int $studentId,
        ?int $weightGrams = null
    ): AcademyCompetitionRegistration {
        return $this->write(
            $request,
            $organizationId,
            ['parent'],
            'competitions.apply',
            function ($actor) use (
                $request,
                $organizationId,
                $competitionId,
                $divisionId,
                $studentId,
                $weightGrams
            ) {
                $student = $this->guardians->requireLinkedStudent(
                    $actor,
                    $organizationId,
                    $studentId
                );

                $guardian = DB::table('guardians as g')
                    ->join('guardian_student as gs', function ($join) {
                        $join->on('gs.guardian_id', '=', 'g.id')
                            ->on(
                                'gs.organization_id',
                                '=',
                                'g.organization_id'
                            );
                    })
                    ->where('g.organization_id', $organizationId)
                    ->where('g.user_id', $actor->id)
                    ->where('g.is_active', true)
                    ->where('gs.student_id', $studentId)
                    ->where('gs.portal_access_enabled', true)
                    ->select('g.id')
                    ->lockForUpdate()
                    ->first();

                abort_unless($guardian, 403);

                [$competition, $division] = $this->eventAndDivision(
                    $organizationId,
                    $competitionId,
                    $divisionId
                );

                if (
                    in_array(
                        $division->discipline,
                        ['team_sparring', 'team_pattern'],
                        true
                    )
                ) {
                    throw ValidationException::withMessages([
                        'division_id' => 'Team registration requires a roster.',
                    ]);
                }

                if (
                    $weightGrams !== null
                    && ($weightGrams < 1 || $weightGrams > 1000000)
                ) {
                    throw ValidationException::withMessages([
                        'weight_g' => 'Invalid weight.',
                    ]);
                }

                if (
                    $division->minimum_weight_g === null
                    && $division->maximum_weight_g === null
                ) {
                    $weightGrams = null;
                }

                $reasons = $this->eligibility->reasons(
                    $competition,
                    $division,
                    $student,
                    $weightGrams
                );

                if ($reasons !== []) {
                    throw ValidationException::withMessages([
                        'eligibility' => $reasons,
                    ]);
                }

                $existing = AcademyCompetitionRegistration::query()
                    ->where('organization_id', $organizationId)
                    ->where('division_id', $divisionId)
                    ->where('student_id', $studentId)
                    ->lockForUpdate()
                    ->first();

                abort_if($existing !== null, 409);

                $registration = new AcademyCompetitionRegistration;

                $registration->forceFill([
                    'organization_id' => $organizationId,
                    'competition_id' => $competitionId,
                    'division_id' => $divisionId,
                    'student_id' => $studentId,
                    'guardian_id' => $guardian->id,
                    'submitted_by' => $actor->id,
                    'status' => 'pending',
                    'belt_rank' => $student->belt_rank,
                    'dan' => $student->dan ?? 0,
                    'weight_g' => $weightGrams,
                    'fee_minor' => $division->fee_minor,
                    'currency' => $division->currency,
                ])->saveOrFail();

                $this->auditRegistration(
                    $request,
                    $actor,
                    $registration,
                    'registration_submitted'
                );

                app(AcademyCompetitionFinance::class)
                    ->notify($registration, 'registration_submitted');

                return $registration;
            }
        );
    }

    private function preventConflict(
        int $organizationId,
        int $actorId,
        AcademyCompetitionRegistration $registration
    ): void {
        abort_if(
            (int) $registration->submitted_by === $actorId,
            403
        );

        $student = DB::table('students')
            ->where('organization_id', $organizationId)
            ->where('id', $registration->student_id)
            ->lockForUpdate()
            ->first();

        abort_unless($student, 404);

        abort_if((int) $student->user_id === $actorId, 403);

        $guardian = DB::table('guardians as g')
            ->join('guardian_student as gs', function ($join) {
                $join->on('gs.guardian_id', '=', 'g.id')
                    ->on(
                        'gs.organization_id',
                        '=',
                        'g.organization_id'
                    );
            })
            ->where('g.organization_id', $organizationId)
            ->where('g.user_id', $actorId)
            ->where('gs.student_id', $registration->student_id)
            ->lockForUpdate()
            ->first();

        abort_if($guardian !== null, 403);
    }

    private function coach(
        int $organizationId,
        int $profileId
    ): User {
        $profile = DB::table('academy_coach_profiles')
            ->where('organization_id', $organizationId)
            ->where('id', $profileId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($profile, 404);

        $coach = User::query()
            ->whereKey($profile->user_id)
            ->lockForUpdate()
            ->first();

        abort_unless(
            $coach
            && $coach->is_active
            && ! $coach->must_change_password
            && ! $coach->isDeveloper(),
            403
        );

        $membership = DB::table('organization_memberships as m')
            ->join(
                'organization_user_roles as ur',
                'ur.membership_id',
                '=',
                'm.id'
            )
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('m.organization_id', $organizationId)
            ->where('m.user_id', $coach->id)
            ->where('m.is_active', true)
            ->where('r.name', 'coach')
            ->where('r.guard_name', 'web')
            ->select('m.id')
            ->lockForUpdate()
            ->first();

        abort_unless($membership, 403);

        return $coach;
    }

    public function assign(
        Request $request,
        int $organizationId,
        int $registrationId,
        ?int $profileId
    ): AcademyCompetitionRegistration {
        return $this->write(
            $request,
            $organizationId,
            ['owner'],
            'competitions.manage',
            function ($actor) use (
                $request,
                $organizationId,
                $registrationId,
                $profileId
            ) {
                $registration = $this->registration(
                    $organizationId,
                    $registrationId
                );

                abort_unless($registration->status === 'pending', 409);

                $old = $registration->assigned_coach_profile_id;

                abort_if($old === $profileId, 409);

                if ($profileId !== null) {
                    $coach = $this->coach($organizationId, $profileId);

                    $this->preventConflict(
                        $organizationId,
                        (int) $coach->id,
                        $registration
                    );
                }

                $registration->forceFill([
                    'assigned_coach_profile_id' => $profileId,
                    'assigned_by' => $actor->id,
                    'assigned_at' => now('UTC')->format('Y-m-d H:i:s'),
                ])->saveOrFail();

                $this->auditRegistration(
                    $request,
                    $actor,
                    $registration,
                    $profileId === null
                        ? 'reviewer_removed'
                        : 'reviewer_assigned',
                    ['assigned_coach_profile_id' => $old]
                );

                return $registration;
            }
        );
    }

    public function review(
        Request $request,
        int $organizationId,
        int $registrationId,
        string $decision,
        ?string $reason = null
    ): AcademyCompetitionRegistration {
        return $this->write(
            $request,
            $organizationId,
            ['owner', 'coach'],
            'competitions.approve',
            function ($actor, $role) use (
                $request,
                $organizationId,
                $registrationId,
                $decision,
                $reason
            ) {
                $registration = $this->registration(
                    $organizationId,
                    $registrationId
                );

                if ($role === 'coach') {
                    abort_unless(
                        $registration->assigned_coach_profile_id !== null,
                        403
                    );

                    $coach = $this->coach(
                        $organizationId,
                        $registration->assigned_coach_profile_id
                    );

                    abort_unless(
                        (int) $coach->id === (int) $actor->id,
                        403
                    );
                }

                $this->preventConflict(
                    $organizationId,
                    (int) $actor->id,
                    $registration
                );

                abort_unless($registration->status === 'pending', 409);

                if (! in_array($decision, ['approved', 'rejected'], true)) {
                    throw ValidationException::withMessages([
                        'decision' => 'Invalid review decision.',
                    ]);
                }

                $reason = trim($reason ?? '');

                if (
                    mb_strlen($reason) > 1000
                    || ($decision === 'rejected' && $reason === '')
                ) {
                    throw ValidationException::withMessages([
                        'reason' => 'A valid rejection reason is required.',
                    ]);
                }

                if ($decision === 'approved') {
                    [$competition, $division] = $this->eventAndDivision(
                        $organizationId,
                        (int) $registration->competition_id,
                        (int) $registration->division_id
                    );

                    $student = Student::query()
                        ->where('organization_id', $organizationId)
                        ->whereKey($registration->student_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_unless(
                        in_array(
                            $competition->status,
                            ['published', 'registration_closed'],
                            true
                        )
                        && now('UTC')->lt(
                            CarbonImmutable::parse(
                                $competition->starts_at_utc,
                                'UTC'
                            )
                        ),
                        409
                    );

                    $guardian = DB::table('guardians')
                        ->where('organization_id', $organizationId)
                        ->where('id', $registration->guardian_id)
                        ->where('user_id', $registration->submitted_by)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($guardian, 409);

                    $parent = User::query()
                        ->whereKey($registration->submitted_by)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($parent, 409);

                    $this->guardians->requireLinkedStudent(
                        $parent,
                        $organizationId,
                        (int) $student->id
                    );

                    $reasons = array_diff(
                        $this->eligibility->reasons(
                            $competition,
                            $division,
                            $student,
                            $registration->weight_g
                        ),
                        ['registration_not_open', 'registration_expired']
                    );

                    if (
                        $reasons !== []
                        || $student->belt_rank !== $registration->belt_rank
                        || (int) $student->dan !== (int) $registration->dan
                        || $division->fee_minor !== $registration->fee_minor
                        || $division->currency !== $registration->currency
                    ) {
                        throw ValidationException::withMessages([
                            'eligibility' => 'Registration eligibility has changed.',
                        ]);
                    }
                }

                $registration->forceFill([
                    'status' => $decision,
                    'review_reason' => $reason !== '' ? $reason : null,
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => now('UTC')->format('Y-m-d H:i:s'),
                ])->saveOrFail();

                $this->auditRegistration(
                    $request,
                    $actor,
                    $registration,
                    'registration_'.$decision,
                    ['status' => 'pending']
                );

                $finance = app(AcademyCompetitionFinance::class);

                if ($decision === 'approved') {
                    $finance->approved($request, $registration);
                }

                $finance->notify(
                    $registration,
                    'registration_'.$decision
                );

                return $registration;
            }
        );
    }

    public function recordResult(
        Request $request,
        int $organizationId,
        int $registrationId,
        string $result
    ): AcademyCompetitionResult {
        abort_unless(
            config('competitions.results_enabled', false),
            404
        );

        return $this->write(
            $request,
            $organizationId,
            ['owner', 'coach'],
            'competitions.record-results',
            function ($actor, $role) use (
                $request,
                $organizationId,
                $registrationId,
                $result
            ) {
                abort_unless(
                    config('competitions.results_enabled', false),
                    404
                );

                $registration = $this->registration(
                    $organizationId,
                    $registrationId
                );

                if ($role === 'coach') {
                    abort_unless(
                        $registration->assigned_coach_profile_id !== null,
                        403
                    );

                    $coach = $this->coach(
                        $organizationId,
                        $registration->assigned_coach_profile_id
                    );

                    abort_unless(
                        (int) $coach->id === (int) $actor->id,
                        403
                    );
                }

                $this->preventConflict(
                    $organizationId,
                    (int) $actor->id,
                    $registration
                );

                abort_unless(
                    $registration->status === 'approved'
                    && $registration->reviewed_by
                    && $registration->reviewed_at,
                    409
                );

                if (! in_array(
                    $result,
                    [
                        'gold',
                        'silver',
                        'bronze',
                        'participation',
                        'withdrawn',
                        'absent',
                        'disqualified',
                    ],
                    true
                )) {
                    throw ValidationException::withMessages([
                        'result' => 'Invalid competition result.',
                    ]);
                }

                [$competition, $division] = $this->eventAndDivision(
                    $organizationId,
                    (int) $registration->competition_id,
                    (int) $registration->division_id
                );

                abort_unless(
                    in_array(
                        $competition->status,
                        ['published', 'registration_closed'],
                        true
                    ),
                    409
                );

                $starts = CarbonImmutable::parse(
                    $competition->starts_at_utc,
                    'UTC'
                );

                abort_unless(
                    now('UTC')->greaterThanOrEqualTo($starts),
                    409
                );

                $student = Student::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($registration->student_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = AcademyCompetitionResult::query()
                    ->where('organization_id', $organizationId)
                    ->where('registration_id', $registration->id)
                    ->lockForUpdate()
                    ->first();

                abort_if($existing !== null, 409);

                abort_unless(
                    (int) $division->fee_minor
                        === (int) $registration->fee_minor
                    && $division->currency === $registration->currency
                    && $registration->currency === 'MYR',
                    409
                );

                if (! in_array(
                    $result,
                    ['withdrawn', 'absent'],
                    true
                )) {
                    app(AcademyCompetitionFinance::class)
                        ->requireClearance($registration);
                }

                $record = new AcademyCompetitionResult;

                $record->forceFill([
                    'organization_id' => $organizationId,
                    'registration_id' => $registration->id,
                    'competition_id' => $competition->id,
                    'division_id' => $division->id,
                    'student_id' => $student->id,
                    'result' => $result,
                    'discipline' => $division->discipline,
                    'division_name' => $division->name,
                    'competition_title' => $competition->title,
                    'belt_rank' => $registration->belt_rank,
                    'dan' => $registration->dan,
                    'competition_date' => $starts
                        ->setTimezone($competition->timezone)
                        ->toDateString(),
                    'recorded_by' => $actor->id,
                    'recorded_at_utc' => now('UTC')
                        ->format('Y-m-d H:i:s'),
                ])->saveOrFail();

                $this->audit->record(
                    module: 'competitions',
                    action: 'result_recorded',
                    actor: $actor,
                    subject: $record,
                    newValues: [
                        'result_id' => $record->id,
                        'registration_id' => $registration->id,
                        'competition_id' => $competition->id,
                        'division_id' => $division->id,
                        'student_id' => $student->id,
                        'result' => $record->result,
                        'recorded_by' => $actor->id,
                        'recorded_at_utc' => $record->recorded_at_utc,
                        'competition_date' => $record
                            ->getRawOriginal('competition_date'),
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                app(AcademyCompetitionFinance::class)
                    ->notify($registration, 'result_recorded');

                return $record;
            }
        );
    }

    public function studentResultHistory(
        Request $request,
        int $organizationId,
        int $studentId
    ): array {
        abort_unless(
            config('competitions.results_enabled', false),
            404
        );

        return $this->write(
            $request,
            $organizationId,
            ['owner', 'parent'],
            'competitions.view',
            function ($actor, $role) use (
                $organizationId,
                $studentId
            ) {
                if ($role === 'parent') {
                    $this->guardians->requireLinkedStudent(
                        $actor,
                        $organizationId,
                        $studentId
                    );
                } else {
                    Student::query()
                        ->where('organization_id', $organizationId)
                        ->whereKey($studentId)
                        ->firstOrFail();
                }

                $query = DB::table('academy_competition_results')
                    ->where('organization_id', $organizationId)
                    ->where('student_id', $studentId);

                $counts = (clone $query)
                    ->selectRaw('result, COUNT(*) as aggregate')
                    ->groupBy('result')
                    ->pluck('aggregate', 'result');

                $history = $query
                    ->orderByDesc('competition_date')
                    ->orderByDesc('id')
                    ->get([
                        'id',
                        'competition_title',
                        'competition_date',
                        'discipline',
                        'division_name',
                        'belt_rank',
                        'dan',
                        'result',
                    ]);

                foreach ($history as $entry) {
                    $entry->entry_type = 'individual';
                    $entry->team_name = null;
                }

                if (
                    config('competitions.teams_enabled', false)
                    && Schema::hasTable(
                        'academy_competition_team_results'
                    )
                    && Schema::hasTable(
                        'academy_competition_team_result_members'
                    )
                ) {
                    $teamHistory = DB::table(
                        'academy_competition_team_result_members as rm'
                    )
                        ->join(
                            'academy_competition_team_results as tr',
                            'tr.id',
                            '=',
                            'rm.team_result_id'
                        )
                        ->where('rm.organization_id', $organizationId)
                        ->where('tr.organization_id', $organizationId)
                        ->whereColumn('tr.team_id', 'rm.team_id')
                        ->where('rm.student_id', $studentId)
                        ->get([
                            'tr.id',
                            'tr.team_name',
                            'tr.competition_title',
                            'tr.competition_date',
                            'tr.discipline',
                            'tr.division_name',
                            'rm.belt_rank',
                            'rm.dan',
                            'tr.result',
                        ]);

                    foreach ($teamHistory as $entry) {
                        $entry->entry_type = 'team';

                        $counts->put(
                            $entry->result,
                            (int) $counts->get($entry->result, 0) + 1
                        );
                    }

                    $history = $history
                        ->concat($teamHistory)
                        ->sortByDesc('competition_date')
                        ->values();
                }

                return [
                    'gold' => (int) $counts->get('gold', 0),
                    'silver' => (int) $counts->get('silver', 0),
                    'bronze' => (int) $counts->get('bronze', 0),
                    'participation' => (int) $counts->get(
                        'participation',
                        0
                    ),
                    'total_medals' => (int) $counts->get('gold', 0)
                        + (int) $counts->get('silver', 0)
                        + (int) $counts->get('bronze', 0),
                    'history' => $history,
                ];
            }
        );
    }
}
