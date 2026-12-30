<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AcademyCompetitionTeamFinance;
use App\Services\AcademyCompetitionTeamPortal;
use App\Services\AcademyCompetitionTeamService;
use App\Services\OrganizationAuthorization;
use App\Services\OrganizationContext;
use App\Services\OrganizationStaffAuthorization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AcademyCompetitionTeamController extends Controller
{
    public function __construct(
        private AcademyCompetitionTeamService $teams,
        private AcademyCompetitionTeamPortal $portal,
        private AcademyCompetitionTeamFinance $finance,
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
            && config('competitions.teams_enabled', false),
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

        abort_unless(
            Schema::hasTable('academy_competition_teams')
            && Schema::hasTable('academy_competition_team_members')
            && Schema::hasColumn(
                'academy_competition_divisions',
                'team_fee_mode'
            ),
            503
        );

        if (config('competitions.team_finance_enabled', false)) {
            abort_unless(
                Schema::hasTable('academy_competition_team_charges'),
                503
            );
        }

        if (config('competitions.results_enabled', false)) {
            abort_unless(
                Schema::hasTable('academy_competition_team_results')
                && Schema::hasTable('academy_competition_team_result_members'),
                503
            );
        }

        return [$actor, $organization, $role];
    }

    public function index(Request $request): View
    {
        [$actor, $organization, $role] = $this->context(
            $request,
            ['owner'],
            'competitions.manage'
        );

        $org = (int) $organization->id;

        $divisions = DB::table('academy_competition_divisions as d')
            ->join(
                'academy_competitions as c',
                'c.id',
                '=',
                'd.competition_id'
            )
            ->where('d.organization_id', $org)
            ->where('c.organization_id', $org)
            ->where('c.status', 'published')
            ->where('c.registration_closes_at_utc', '>', now('UTC'))
            ->where('c.starts_at_utc', '>', now('UTC'))
            ->whereIn('d.discipline', [
                'team_sparring',
                'team_pattern',
            ])
            ->orderBy('c.starts_at_utc')
            ->orderBy('d.name')
            ->get([
                'd.id',
                'd.name',
                'd.competition_id',
                'd.discipline',
                'd.fee_minor',
                'd.team_fee_mode',
                'c.title',
            ]);

        $teams = DB::table('academy_competition_teams as t')
            ->join(
                'academy_competition_divisions as d',
                'd.id',
                '=',
                't.division_id'
            )
            ->join(
                'academy_competitions as c',
                'c.id',
                '=',
                't.competition_id'
            )
            ->where('t.organization_id', $org)
            ->where('d.organization_id', $org)
            ->where('c.organization_id', $org)
            ->whereColumn('d.competition_id', 't.competition_id')
            ->whereIn('d.discipline', [
                'team_pattern',
                'team_sparring',
            ])
            ->orderByDesc('t.id')
            ->paginate(15, [
                't.id',
                't.name',
                't.status',
                't.minimum_members',
                't.maximum_members',
                't.competition_id',
                't.division_id',
                'd.name as division_name',
                'd.discipline',
                'd.minimum_weight_g',
                'd.maximum_weight_g',
                'd.fee_minor',
                'd.team_fee_mode',
                'c.title as competition_title',
                'c.starts_at_utc',
                'c.registration_closes_at_utc',
                'c.status as competition_status',
                'c.timezone',
            ]);

        $teamIds = $teams->getCollection()->pluck('id');

        $members = DB::table('academy_competition_team_members as tm')
            ->join(
                'academy_competition_teams as t',
                't.id',
                '=',
                'tm.team_id'
            )
            ->join('students as s', 's.id', '=', 'tm.student_id')
            ->where('tm.organization_id', $org)
            ->where('t.organization_id', $org)
            ->where('s.organization_id', $org)
            ->whereColumn('tm.division_id', 't.division_id')
            ->whereIn('tm.team_id', $teamIds)
            ->orderBy('s.name')
            ->get([
                'tm.id',
                'tm.team_id',
                'tm.student_id',
                'tm.status',
                'tm.weight_g',
                'tm.belt_rank',
                's.name',
            ])
            ->groupBy('team_id');

        $students = DB::table('students')
            ->where('organization_id', $org)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'student_code',
                'belt_rank',
            ]);

        $charges = collect();

        if (config('competitions.team_finance_enabled', false)) {
            $charges = DB::table('academy_competition_team_charges as ch')
                ->join('academy_invoices as i', 'i.id', '=', 'ch.invoice_id')
                ->where('ch.organization_id', $org)
                ->where('i.organization_id', $org)
                ->whereIn('ch.team_id', $teamIds)
                ->get([
                    'ch.team_id',
                    'ch.student_id',
                    'ch.fee_minor',
                    'ch.fee_mode',
                    'i.status as invoice_status',
                ])
                ->groupBy('team_id');
        }

        $results = collect();

        if (config('competitions.results_enabled', false)) {
            $results = DB::table('academy_competition_team_results')
                ->where('organization_id', $org)
                ->whereIn('team_id', $teamIds)
                ->pluck('result', 'team_id');
        }

        return view('academy.competitions.teams', [
            'organization' => $organization,
            'role' => $role,
            'divisions' => $divisions,
            'teams' => $teams,
            'members' => $members,
            'students' => $students,
            'charges' => $charges,
            'results' => $results,
            'canResult' => config('competitions.results_enabled', false)
                && $this->permissions->allows(
                    $actor,
                    $request->session(),
                    'competitions.record-results'
                ),
            'canRespond' => false,
        ]);
    }

    public function parentPortal(Request $request): View
    {
        [$actor, $organization, $role] = $this->context(
            $request,
            ['parent'],
            'competitions.view'
        );

        $org = (int) $organization->id;

        $teams = $this->portal->teams($request, $org);

        $results = collect();

        if (config('competitions.results_enabled', false)) {
            $rows = $teams->getCollection();

            $results = DB::table(
                'academy_competition_team_result_members as rm'
            )
                ->join(
                    'academy_competition_team_results as tr',
                    'tr.id',
                    '=',
                    'rm.team_result_id'
                )
                ->join(
                    'academy_competition_team_members as tm',
                    'tm.id',
                    '=',
                    'rm.team_member_id'
                )
                ->where('rm.organization_id', $org)
                ->where('tr.organization_id', $org)
                ->where('tm.organization_id', $org)
                ->whereColumn('rm.team_id', 'tr.team_id')
                ->whereColumn('rm.team_id', 'tm.team_id')
                ->whereColumn('rm.student_id', 'tm.student_id')
                ->whereIn('tm.id', $rows->pluck('id'))
                ->pluck('tr.result', 'tm.id');
        }

        return view('academy.competitions.teams', [
            'organization' => $organization,
            'role' => $role,
            'teams' => $teams,
            'results' => $results,
            'members' => collect(),
            'students' => collect(),
            'divisions' => collect(),
            'charges' => collect(),
            'canResult' => false,
            'canRespond' => $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.apply'
            ),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [, $organization] = $this->context(
            $request,
            ['owner'],
            'competitions.manage'
        );

        $data = $request->validate([
            'division_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:120'],
            'minimum' => ['required', 'integer', 'min:2', 'max:65535'],
            'maximum' => [
                'required', 'integer', 'gte:minimum', 'max:65535',
            ],
        ]);

        $division = DB::table('academy_competition_divisions')
            ->where('organization_id', $organization->id)
            ->where('id', $data['division_id'])
            ->whereIn('discipline', [
                'team_pattern',
                'team_sparring',
            ])
            ->first();

        abort_unless($division, 404);

        $this->teams->create(
            $request,
            (int) $organization->id,
            (int) $division->competition_id,
            (int) $division->id,
            $data['name'],
            (int) $data['minimum'],
            (int) $data['maximum']
        );

        return $this->done('created');
    }

    public function invite(
        Request $request,
        int $team
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner'],
            'competitions.manage'
        );

        $data = $request->validate([
            'student_id' => ['required', 'integer', 'min:1'],
            'weight_kg' => [
                'nullable',
                'string',
                'regex:/\A(?:0|[1-9][0-9]{0,3})(?:\.[0-9]{1,3})?\z/',
            ],
        ]);

        $weight = null;

        if (filled($data['weight_kg'] ?? null)) {
            $parts = explode('.', $data['weight_kg']);

            $weight = (int) $parts[0] * 1000
                + (int) str_pad($parts[1] ?? '', 3, '0');

            if ($weight < 1 || $weight > 1000000) {
                throw ValidationException::withMessages([
                    'weight_kg' => 'Invalid weight.',
                ]);
            }
        }

        $this->teams->invite(
            $request,
            (int) $organization->id,
            $team,
            (int) $data['student_id'],
            $weight
        );

        return $this->done('invited');
    }

    public function remove(
        Request $request,
        int $team
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner'],
            'competitions.manage'
        );

        $data = $request->validate([
            'student_id' => ['required', 'integer', 'min:1'],
        ]);

        $this->teams->remove(
            $request,
            (int) $organization->id,
            $team,
            (int) $data['student_id']
        );

        return $this->done('removed');
    }

    public function respond(
        Request $request,
        int $team
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['parent'],
            'competitions.apply'
        );

        $data = $request->validate([
            'student_id' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'in:accept,decline'],
        ]);

        $this->portal->respond(
            $request,
            (int) $organization->id,
            $team,
            (int) $data['student_id'],
            $data['decision'] === 'accept'
        );

        return redirect()
            ->route('academy.competitions.teams.parent')
            ->with('team_success', 'responded');
    }

    public function lock(
        Request $request,
        int $team
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner'],
            'competitions.manage'
        );

        $this->teams->lockRoster(
            $request,
            (int) $organization->id,
            $team
        );

        return $this->done('locked');
    }

    public function issue(
        Request $request,
        int $team
    ): RedirectResponse {
        abort_unless(
            config('competitions.team_finance_enabled', false),
            404
        );

        [, $organization] = $this->context(
            $request,
            ['owner'],
            'competitions.manage'
        );

        $data = $request->validate([
            'payer_student_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $this->finance->issue(
            $request,
            (int) $organization->id,
            $team,
            isset($data['payer_student_id'])
                ? (int) $data['payer_student_id']
                : null
        );

        return $this->done('invoiced');
    }

    public function result(
        Request $request,
        int $team
    ): RedirectResponse {
        abort_unless(
            config('competitions.results_enabled', false),
            404
        );

        [, $organization] = $this->context(
            $request,
            ['owner'],
            'competitions.record-results'
        );

        $data = $request->validate([
            'result' => [
                'required',
                'string',
                Rule::in(array_keys(config('competitions.results'))),
            ],
            'students' => ['required', 'array', 'min:2'],
            'students.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $this->teams->recordTeamResult(
            $request,
            (int) $organization->id,
            $team,
            $data['result'],
            array_values(array_map('intval', $data['students']))
        );

        return $this->done('recorded');
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()
            ->route('academy.competitions.teams.index')
            ->with('team_success', $message);
    }
}
