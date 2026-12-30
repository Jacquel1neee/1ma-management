<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AcademyCompetitionRegistrationService;
use App\Services\AcademyCompetitionTeamService;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use App\Services\OrganizationStaffAuthorization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class AcademyCompetitionHistoryController extends Controller
{
    public function __construct(
        private AcademyCompetitionRegistrationService $registrations,
        private AcademyCompetitionTeamService $teams,
        private OrganizationAuthorization $permissions,
        private OrganizationContext $organizations,
        private OrganizationStaffAuthorization $staff
    ) {}

    private function context(
        Request $request,
        array $roles,
        string $permission
    ): array {
        abort_unless(
            config('competitions.registration_enabled', false)
            && config('competitions.results_enabled', false),
            404
        );

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        $actor = User::query()->find(
            $request->user()->getKey()
        );

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper(),
            403
        );

        $membership = $this->organizations->resolve(
            $actor,
            $request->session()
        );

        $role = $this->permissions->role(
            $actor,
            $request->session()
        );

        abort_unless(
            $membership
            && $membership->is_active
            && in_array($role, $roles, true)
            && $request->attributes->get('active_role') === $role
            && $request->attributes->get('organization_id')
                === (int) $membership->organization_id
            && $this->staff->organizationId($actor)
                === (int) $membership->organization_id
            && $this->permissions->allows(
                $actor,
                $request->session(),
                $permission
            ),
            403
        );

        $organization = $membership->organization;

        abort_unless(
            $organization && $organization->is_active,
            403
        );

        abort_unless(
            Schema::hasTable('academy_competitions')
            && Schema::hasTable('academy_competition_divisions')
            && Schema::hasTable('academy_competition_registrations'),
            503
        );

        if (config('competitions.results_enabled', false)) {
            abort_unless(
                Schema::hasTable('academy_competition_results'),
                503
            );
        }

        if (! $request->isMethod('GET')) {
            $request->validate([
                'organization_id' => [
                    'required', 'integer', 'min:1',
                ],
            ]);

            abort_unless(
                (int) $request->input('organization_id')
                    === (int) $organization->id,
                403
            );
        }

        return [$actor, $organization, $role];
    }

    private function children(int $org, int $actor)
    {
        return DB::table('students as s')
            ->join(
                'guardian_student as gs',
                'gs.student_id',
                '=',
                's.id'
            )
            ->join('guardians as g', 'g.id', '=', 'gs.guardian_id')
            ->where('s.organization_id', $org)
            ->where('gs.organization_id', $org)
            ->where('g.organization_id', $org)
            ->where('g.user_id', $actor)
            ->where('g.is_active', true)
            ->where('gs.portal_access_enabled', true)
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->orderBy('s.name')
            ->distinct()
            ->get([
                's.id',
                's.name',
                's.belt_rank',
                's.dan',
            ]);
    }

    private function academySummary(
        Request $request,
        int $org,
        ?int $competitionId
    ): array {
        $teamsEnabled = config('competitions.teams_enabled', false);

        if ($teamsEnabled) {
            abort_unless(
                Schema::hasTable('academy_competition_team_results')
                && Schema::hasTable(
                    'academy_competition_team_result_members'
                ),
                503
            );
        }

        if ($competitionId !== null && $teamsEnabled) {
            return $this->teams->medalSummary(
                $request,
                $org,
                $competitionId
            );
        }

        $individual = DB::table('academy_competition_results')
            ->where('organization_id', $org)
            ->when(
                $competitionId !== null,
                fn ($query) => $query->where(
                    'competition_id',
                    $competitionId
                )
            )
            ->whereIn('result', ['gold', 'silver', 'bronze'])
            ->selectRaw('result, COUNT(*) AS aggregate')
            ->groupBy('result')
            ->pluck('aggregate', 'result');

        $team = collect();

        if ($teamsEnabled) {
            $team = DB::table('academy_competition_team_results')
                ->where('organization_id', $org)
                ->whereIn('result', ['gold', 'silver', 'bronze'])
                ->selectRaw('result, COUNT(*) AS aggregate')
                ->groupBy('result')
                ->pluck('aggregate', 'result');
        }

        $summary = ['total_medals' => 0];

        foreach (['gold', 'silver', 'bronze'] as $medal) {
            $individualCount = (int) $individual->get($medal, 0);
            $teamCount = (int) $team->get($medal, 0);

            $summary[$medal] = [
                'individual' => $individualCount,
                'team' => $teamCount,
                'total' => $individualCount + $teamCount,
            ];

            $summary['total_medals'] += $individualCount + $teamCount;
        }

        return $summary;
    }

    public function index(Request $request): View
    {
        [$actor, $organization, $role] = $this->context(
            $request,
            ['owner', 'parent'],
            'competitions.view'
        );

        $org = (int) $organization->id;
        $owner = $role === 'owner';

        $filters = $request->validate([
            'competition_id' => [
                'nullable',
                'integer',
                'min:1',
            ],
            'student_id' => [
                'nullable',
                'integer',
                'min:1',
            ],
        ]);

        $competitionId = isset($filters['competition_id'])
            ? (int) $filters['competition_id']
            : null;

        $studentId = isset($filters['student_id'])
            ? (int) $filters['student_id']
            : null;

        abort_if(! $owner && $competitionId !== null, 403);

        $competitions = collect();
        $summary = null;
        $student = null;
        $history = null;

        if ($owner) {
            $competitions = DB::table('academy_competitions')
                ->where('organization_id', $org)
                ->orderByDesc('starts_at_utc')
                ->orderByDesc('id')
                ->get([
                    'id',
                    'title',
                    'starts_at_utc',
                    'timezone',
                ]);

            if ($competitionId !== null) {
                abort_unless(
                    $competitions->contains(
                        fn ($event) => (int) $event->id === $competitionId
                    ),
                    404
                );
            }

            $summary = $this->academySummary(
                $request,
                $org,
                $competitionId
            );

            $students = DB::table('students')
                ->where('organization_id', $org)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get([
                    'id',
                    'name',
                    'student_code',
                    'belt_rank',
                ]);
        } else {
            $students = $this->children(
                $org,
                (int) $actor->id
            )->unique('id')->values();

            if ($studentId === null && $students->count() === 1) {
                $studentId = (int) $students->first()->id;
            }
        }

        if ($studentId !== null) {
            $student = $students->first(
                fn ($row) => (int) $row->id === $studentId
            );

            abort_unless($student, $owner ? 404 : 403);

            $history = $this->registrations->studentResultHistory(
                $request,
                $org,
                $studentId
            );
        }

        return view('academy.competitions.history', compact(
            'organization',
            'role',
            'owner',
            'competitions',
            'competitionId',
            'summary',
            'students',
            'student',
            'studentId',
            'history'
        ));
    }
}
