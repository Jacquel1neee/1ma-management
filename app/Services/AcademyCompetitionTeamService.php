<?php

namespace App\Services;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionDivision;
use App\Models\AcademyCompetitionTeam;
use App\Models\AcademyCompetitionTeamMember;
use App\Models\AcademyCompetitionTeamResult;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcademyCompetitionTeamService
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
            config('competitions.registration_enabled', false)
            && config('competitions.teams_enabled', false),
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

    private function team(
        int $org,
        int $id
    ): AcademyCompetitionTeam {
        return AcademyCompetitionTeam::query()
            ->where('organization_id', $org)
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function division(
        int $org,
        int $eventId,
        int $divisionId
    ): array {
        $event = AcademyCompetition::query()
            ->where('organization_id', $org)
            ->whereKey($eventId)
            ->lockForUpdate()
            ->firstOrFail();

        $division = AcademyCompetitionDivision::query()
            ->where('organization_id', $org)
            ->where('competition_id', $eventId)
            ->whereKey($divisionId)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            in_array(
                $division->discipline,
                ['team_sparring', 'team_pattern'],
                true
            ),
            422
        );

        abort_unless(
            $event->status === 'published'
            && now('UTC')->lt(
                CarbonImmutable::parse(
                    $event->registration_closes_at_utc,
                    'UTC'
                )
            ),
            409
        );

        return [$event, $division];
    }

    private function log(
        Request $request,
        User $actor,
        AcademyCompetitionTeam $team,
        string $action,
        array $values = []
    ): void {
        $this->audit->record(
            module: 'competitions',
            action: $action,
            actor: $actor,
            subject: $team,
            newValues: array_merge([
                'team_id' => $team->id,
                'competition_id' => $team->competition_id,
                'division_id' => $team->division_id,
                'status' => $team->status,
            ], $values),
            request: $request,
            organizationId: (int) $team->organization_id
        );
    }

    private function checkStudent(
        AcademyCompetition $event,
        AcademyCompetitionDivision $division,
        Student $student,
        ?int $weight
    ): void {
        $reasons = $this->eligibility->reasons(
            $event,
            $division,
            $student,
            $weight
        );

        if ($reasons !== []) {
            throw ValidationException::withMessages([
                'eligibility' => $reasons,
            ]);
        }
    }

    public function create(
        Request $request,
        int $org,
        int $eventId,
        int $divisionId,
        string $name,
        int $minimum,
        int $maximum
    ): AcademyCompetitionTeam {
        return $this->write(
            $request,
            $org,
            ['owner'],
            'competitions.manage',
            function ($actor) use (
                $request,
                $org,
                $eventId,
                $divisionId,
                $name,
                $minimum,
                $maximum
            ) {
                $this->division($org, $eventId, $divisionId);

                $name = trim($name);

                if (
                    $name === ''
                    || mb_strlen($name) > 120
                    || $minimum < 2
                    || $maximum < $minimum
                    || $maximum > 65535
                ) {
                    throw ValidationException::withMessages([
                        'team' => 'Invalid team name or roster size.',
                    ]);
                }

                abort_if(
                    AcademyCompetitionTeam::query()
                        ->where('organization_id', $org)
                        ->where('division_id', $divisionId)
                        ->where('name', $name)
                        ->exists(),
                    409
                );

                $team = new AcademyCompetitionTeam;

                $team->forceFill([
                    'organization_id' => $org,
                    'competition_id' => $eventId,
                    'division_id' => $divisionId,
                    'name' => $name,
                    'minimum_members' => $minimum,
                    'maximum_members' => $maximum,
                    'status' => 'draft',
                    'created_by' => $actor->id,
                ])->saveOrFail();

                $this->log(
                    $request,
                    $actor,
                    $team,
                    'team_created',
                    [
                        'name' => $team->name,
                        'minimum_members' => $minimum,
                        'maximum_members' => $maximum,
                    ]
                );

                return $team;
            }
        );
    }

    public function invite(
        Request $request,
        int $org,
        int $teamId,
        int $studentId,
        ?int $weight = null
    ): AcademyCompetitionTeamMember {
        return $this->write(
            $request,
            $org,
            ['owner'],
            'competitions.manage',
            function ($actor) use (
                $request,
                $org,
                $teamId,
                $studentId,
                $weight
            ) {
                $team = $this->team($org, $teamId);

                abort_unless($team->status === 'draft', 409);

                [$event, $division] = $this->division(
                    $org,
                    $team->competition_id,
                    $team->division_id
                );

                $student = Student::query()
                    ->where('organization_id', $org)
                    ->whereKey($studentId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $division->minimum_weight_g === null
                    && $division->maximum_weight_g === null
                ) {
                    $weight = null;
                }

                if (
                    $weight !== null
                    && ($weight < 1 || $weight > 1000000)
                ) {
                    throw ValidationException::withMessages([
                        'weight' => 'Invalid weight.',
                    ]);
                }

                $this->checkStudent(
                    $event,
                    $division,
                    $student,
                    $weight
                );

                $members = AcademyCompetitionTeamMember::query()
                    ->where('organization_id', $org)
                    ->where('team_id', $teamId)
                    ->lockForUpdate()
                    ->get();

                abort_if(
                    $members->count() >= $team->maximum_members,
                    409
                );

                abort_if(
                    AcademyCompetitionTeamMember::query()
                        ->where('organization_id', $org)
                        ->where('division_id', $division->id)
                        ->where('student_id', $studentId)
                        ->lockForUpdate()
                        ->first() !== null,
                    409
                );

                $member = new AcademyCompetitionTeamMember;

                $member->forceFill([
                    'organization_id' => $org,
                    'team_id' => $teamId,
                    'division_id' => $division->id,
                    'student_id' => $studentId,
                    'status' => 'invited',
                    'weight_g' => $weight,
                    'belt_rank' => $student->belt_rank,
                    'dan' => $student->dan ?? 0,
                    'invited_by' => $actor->id,
                ])->saveOrFail();

                $this->log(
                    $request,
                    $actor,
                    $team,
                    'team_member_invited',
                    [
                        'team_member_id' => $member->id,
                        'student_id' => $studentId,
                    ]
                );

                app(AcademyCompetitionTeamNotifications::class)
                    ->memberEvent($team, $member, 'team_invited');

                return $member;
            }
        );
    }

    public function respond(
        Request $request,
        int $org,
        int $teamId,
        int $studentId,
        bool $accept
    ): void {
        $this->write(
            $request,
            $org,
            ['parent'],
            'competitions.apply',
            function ($actor) use (
                $request,
                $org,
                $teamId,
                $studentId,
                $accept
            ) {
                $student = $this->guardians->requireLinkedStudent(
                    $actor,
                    $org,
                    $studentId
                );

                $team = $this->team($org, $teamId);

                abort_unless($team->status === 'draft', 409);

                $member = AcademyCompetitionTeamMember::query()
                    ->where('organization_id', $org)
                    ->where('team_id', $teamId)
                    ->where('student_id', $studentId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($accept) {
                    abort_unless($member->status === 'invited', 409);

                    [$event, $division] = $this->division(
                        $org,
                        $team->competition_id,
                        $team->division_id
                    );

                    $this->checkStudent(
                        $event,
                        $division,
                        $student,
                        $member->weight_g
                    );

                    abort_unless(
                        $student->belt_rank === $member->belt_rank
                        && (int) $student->dan === (int) $member->dan,
                        409
                    );

                    $member->forceFill([
                        'status' => 'confirmed',
                        'confirmed_by' => $actor->id,
                        'confirmed_at_utc' => now('UTC')
                            ->format('Y-m-d H:i:s'),
                    ])->saveOrFail();
                } else {
                    if ($member->status === 'confirmed') {
                        abort_unless(
                            (int) $member->confirmed_by
                                === (int) $actor->id,
                            403
                        );
                    }

                    $member->delete();
                }

                app(AcademyCompetitionTeamNotifications::class)
                    ->memberEvent(
                        $team,
                        $member,
                        $accept ? 'team_confirmed' : 'team_withdrawn'
                    );

                $this->log(
                    $request,
                    $actor,
                    $team,
                    $accept
                        ? 'team_member_confirmed'
                        : 'team_member_withdrawn',
                    [
                        'team_member_id' => $member->id,
                        'student_id' => $studentId,
                        'confirmed_by' => $member->confirmed_by,
                    ]
                );
            }
        );
    }

    public function remove(
        Request $request,
        int $org,
        int $teamId,
        int $studentId
    ): void {
        $this->write(
            $request,
            $org,
            ['owner'],
            'competitions.manage',
            function ($actor) use (
                $request,
                $org,
                $teamId,
                $studentId
            ) {
                $team = $this->team($org, $teamId);

                abort_unless($team->status === 'draft', 409);

                $member = AcademyCompetitionTeamMember::query()
                    ->where('organization_id', $org)
                    ->where('team_id', $teamId)
                    ->where('student_id', $studentId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->log(
                    $request,
                    $actor,
                    $team,
                    'team_member_removed',
                    [
                        'team_member_id' => $member->id,
                        'student_id' => $studentId,
                    ]
                );

                app(AcademyCompetitionTeamNotifications::class)
                    ->memberEvent($team, $member, 'team_removed');

                $member->delete();
            }
        );
    }

    public function lockRoster(
        Request $request,
        int $org,
        int $teamId
    ): AcademyCompetitionTeam {
        return $this->write(
            $request,
            $org,
            ['owner'],
            'competitions.manage',
            function ($actor) use (
                $request,
                $org,
                $teamId
            ) {
                $team = $this->team($org, $teamId);

                abort_unless($team->status === 'draft', 409);

                [$event, $division] = $this->division(
                    $org,
                    $team->competition_id,
                    $team->division_id
                );

                $members = AcademyCompetitionTeamMember::query()
                    ->where('organization_id', $org)
                    ->where('team_id', $teamId)
                    ->orderBy('student_id')
                    ->lockForUpdate()
                    ->get();

                abort_unless(
                    $members->count() >= $team->minimum_members
                    && $members->count() <= $team->maximum_members,
                    409
                );

                foreach ($members as $member) {
                    abort_unless(
                        $member->status === 'confirmed'
                        && $member->confirmed_by
                        && $member->confirmed_at_utc,
                        409
                    );

                    $parent = User::query()
                        ->whereKey($member->confirmed_by)
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_unless(! $parent->isDeveloper(), 403);

                    $student = $this->guardians->requireLinkedStudent(
                        $parent,
                        $org,
                        $member->student_id
                    );

                    $this->checkStudent(
                        $event,
                        $division,
                        $student,
                        $member->weight_g
                    );

                    abort_unless(
                        $student->belt_rank === $member->belt_rank
                        && (int) $student->dan === (int) $member->dan,
                        409
                    );
                }

                $team->forceFill([
                    'status' => 'locked',
                    'locked_by' => $actor->id,
                    'locked_at_utc' => now('UTC')
                        ->format('Y-m-d H:i:s'),
                ])->saveOrFail();

                $this->log(
                    $request,
                    $actor,
                    $team,
                    'team_locked',
                    [
                        'member_count' => $members->count(),
                        'locked_by' => $actor->id,
                    ]
                );

                foreach ($members as $member) {
                    app(AcademyCompetitionTeamNotifications::class)
                        ->memberEvent($team, $member, 'team_locked');
                }

                return $team;
            }
        );
    }

    public function recordTeamResult(
        Request $request,
        int $org,
        int $teamId,
        string $result,
        array $studentIds
    ): AcademyCompetitionTeamResult {
        abort_unless(
            config('competitions.results_enabled', false),
            404
        );

        return $this->write(
            $request,
            $org,
            ['owner'],
            'competitions.record-results',
            function ($actor) use (
                $request,
                $org,
                $teamId,
                $result,
                $studentIds
            ) {
                abort_unless(
                    config('competitions.results_enabled', false),
                    404
                );

                $team = $this->team($org, $teamId);

                abort_unless(
                    $team->status === 'locked'
                    && $team->locked_at_utc
                    && $team->locked_by,
                    409
                );

                if (! in_array(
                    $result,
                    [
                        'gold',
                        'silver',
                        'bronze',
                        'participation',
                        'disqualified',
                    ],
                    true
                )) {
                    throw ValidationException::withMessages([
                        'result' => 'Invalid team competition result.',
                    ]);
                }

                if (
                    ! array_is_list($studentIds)
                    || count($studentIds) < $team->minimum_members
                    || count($studentIds) > $team->maximum_members
                ) {
                    throw ValidationException::withMessages([
                        'participants' => 'Invalid participant count.',
                    ]);
                }

                foreach ($studentIds as $id) {
                    if (! is_int($id) || $id < 1) {
                        throw ValidationException::withMessages([
                            'participants' => 'Invalid student identifier.',
                        ]);
                    }
                }

                if (
                    count(array_unique($studentIds))
                    !== count($studentIds)
                ) {
                    throw ValidationException::withMessages([
                        'participants' => 'Duplicate participant.',
                    ]);
                }

                $event = AcademyCompetition::query()
                    ->where('organization_id', $org)
                    ->whereKey($team->competition_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $division = AcademyCompetitionDivision::query()
                    ->where('organization_id', $org)
                    ->where('competition_id', $event->id)
                    ->whereKey($team->division_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    in_array(
                        $event->status,
                        ['published', 'registration_closed'],
                        true
                    )
                    && in_array(
                        $division->discipline,
                        ['team_sparring', 'team_pattern'],
                        true
                    ),
                    409
                );

                $starts = CarbonImmutable::parse(
                    $event->starts_at_utc,
                    'UTC'
                );

                abort_unless(
                    now('UTC')->greaterThanOrEqualTo($starts),
                    409
                );

                app(AcademyCompetitionTeamFinance::class)
                    ->requireClearance($org, $teamId);

                $duplicate =
                    AcademyCompetitionTeamResult::query()
                        ->where('organization_id', $org)
                        ->where('team_id', $teamId)
                        ->lockForUpdate()
                        ->first();

                abort_if($duplicate !== null, 409);

                $members = AcademyCompetitionTeamMember::query()
                    ->where('organization_id', $org)
                    ->where('team_id', $teamId)
                    ->where('division_id', $division->id)
                    ->where('status', 'confirmed')
                    ->whereNotNull('confirmed_by')
                    ->whereNotNull('confirmed_at_utc')
                    ->whereIn('student_id', $studentIds)
                    ->orderBy('student_id')
                    ->lockForUpdate()
                    ->get();

                abort_unless(
                    $members->count() === count($studentIds),
                    409
                );

                foreach ($members as $member) {
                    $student = Student::query()
                        ->where('organization_id', $org)
                        ->whereKey($member->student_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_if(
                        (int) $student->user_id === (int) $actor->id,
                        403
                    );

                    $conflict = DB::table('guardians as g')
                        ->join(
                            'guardian_student as gs',
                            'gs.guardian_id',
                            '=',
                            'g.id'
                        )
                        ->where('g.organization_id', $org)
                        ->where('gs.organization_id', $org)
                        ->where('g.user_id', $actor->id)
                        ->where('gs.student_id', $student->id)
                        ->lockForUpdate()
                        ->first();

                    abort_if($conflict !== null, 403);
                }

                $record = new AcademyCompetitionTeamResult;

                $record->forceFill([
                    'organization_id' => $org,
                    'team_id' => $team->id,
                    'competition_id' => $event->id,
                    'division_id' => $division->id,
                    'team_name' => $team->name,
                    'competition_title' => $event->title,
                    'division_name' => $division->name,
                    'discipline' => $division->discipline,
                    'result' => $result,
                    'competition_date' => $starts
                        ->setTimezone($event->timezone)
                        ->toDateString(),
                    'participant_count' => $members->count(),
                    'recorded_by' => $actor->id,
                    'recorded_at_utc' => now('UTC')
                        ->format('Y-m-d H:i:s'),
                ])->saveOrFail();

                foreach ($members as $member) {
                    DB::table(
                        'academy_competition_team_result_members'
                    )->insert([
                        'organization_id' => $org,
                        'team_result_id' => $record->id,
                        'team_id' => $team->id,
                        'team_member_id' => $member->id,
                        'student_id' => $member->student_id,
                        'belt_rank' => $member->belt_rank,
                        'dan' => $member->dan,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    app(AcademyCompetitionTeamNotifications::class)
                        ->memberEvent(
                            $team,
                            $member,
                            'team_result_recorded'
                        );
                }

                $this->log(
                    $request,
                    $actor,
                    $team,
                    'team_result_recorded',
                    [
                        'team_result_id' => $record->id,
                        'result' => $result,
                        'participant_count' => $members->count(),
                        'recorded_by' => $actor->id,
                    ]
                );

                return $record;
            }
        );
    }

    public function medalSummary(
        Request $request,
        int $org,
        int $competitionId
    ): array {
        abort_unless(
            config('competitions.results_enabled', false),
            404
        );

        return $this->write(
            $request,
            $org,
            ['owner'],
            'competitions.view',
            function () use ($org, $competitionId) {
                AcademyCompetition::query()
                    ->where('organization_id', $org)
                    ->whereKey($competitionId)
                    ->firstOrFail();

                $individual = DB::table('academy_competition_results')
                    ->where('organization_id', $org)
                    ->where('competition_id', $competitionId)
                    ->whereIn('result', ['gold', 'silver', 'bronze'])
                    ->selectRaw('result, COUNT(*) as aggregate')
                    ->groupBy('result')
                    ->pluck('aggregate', 'result');

                $team = DB::table('academy_competition_team_results')
                    ->where('organization_id', $org)
                    ->where('competition_id', $competitionId)
                    ->whereIn('result', ['gold', 'silver', 'bronze'])
                    ->selectRaw('result, COUNT(*) as aggregate')
                    ->groupBy('result')
                    ->pluck('aggregate', 'result');

                $summary = [];

                foreach (['gold', 'silver', 'bronze'] as $medal) {
                    $summary[$medal] = [
                        'individual' => (int) $individual->get($medal, 0),
                        'team' => (int) $team->get($medal, 0),
                        'total' => (int) $individual->get($medal, 0)
                            + (int) $team->get($medal, 0),
                    ];
                }

                $summary['total_medals'] =
                    $summary['gold']['total']
                    + $summary['silver']['total']
                    + $summary['bronze']['total'];

                return $summary;
            }
        );
    }
}
