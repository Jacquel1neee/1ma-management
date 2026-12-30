<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AcademyCompetitionRegistrationService;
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

class AcademyCompetitionWorkflowController extends Controller
{
    public function __construct(
        private AcademyCompetitionRegistrationService $registrations,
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
            config('competitions.registration_enabled', false),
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

    private function entries(int $org)
    {
        return DB::table('academy_competition_registrations as r')
            ->join('students as s', 's.id', '=', 'r.student_id')
            ->join(
                'academy_competitions as c',
                'c.id',
                '=',
                'r.competition_id'
            )
            ->join(
                'academy_competition_divisions as d',
                'd.id',
                '=',
                'r.division_id'
            )
            ->where('r.organization_id', $org)
            ->where('s.organization_id', $org)
            ->where('c.organization_id', $org)
            ->where('d.organization_id', $org)
            ->whereColumn('d.competition_id', 'r.competition_id')
            ->whereNull('s.deleted_at')
            ->whereNotIn('d.discipline', [
                'team_pattern',
                'team_sparring',
            ]);
    }

    private function entryColumns(bool $financial): array
    {
        $columns = [
            'r.id',
            'r.student_id',
            'r.competition_id',
            'r.division_id',
            'r.status',
            'r.belt_rank',
            'r.dan',
            'r.weight_g',
            'r.review_reason',
            'r.assigned_coach_profile_id',
            'r.created_at',
            's.name as student_name',
            'c.title as competition_title',
            'c.starts_at_utc',
            'c.timezone',
            'd.name as division_name',
            'd.discipline',
        ];

        if ($financial) {
            $columns[] = 'r.fee_minor';
            $columns[] = 'r.currency';
        }

        return $columns;
    }

    private function results(int $org, $entries)
    {
        if (! config('competitions.results_enabled', false)) {
            return collect();
        }

        return DB::table('academy_competition_results as cr')
            ->join(
                'academy_competition_registrations as r',
                'r.id',
                '=',
                'cr.registration_id'
            )
            ->where('cr.organization_id', $org)
            ->where('r.organization_id', $org)
            ->whereColumn('cr.student_id', 'r.student_id')
            ->whereColumn('cr.division_id', 'r.division_id')
            ->whereColumn('cr.competition_id', 'r.competition_id')
            ->whereIn(
                'cr.registration_id',
                $entries->getCollection()->pluck('id')
            )
            ->pluck('cr.result', 'cr.registration_id');
    }

    public function parentPortal(Request $request): View
    {
        [$actor, $organization, $role] = $this->context(
            $request,
            ['parent'],
            'competitions.view'
        );

        $org = (int) $organization->id;

        $children = $this->children(
            $org,
            (int) $actor->id
        );

        $events = DB::table('academy_competitions')
            ->where('organization_id', $org)
            ->where('status', 'published')
            ->where('registration_closes_at_utc', '>', now('UTC'))
            ->where('starts_at_utc', '>', now('UTC'))
            ->whereExists(function ($query) use ($org) {
                $query->selectRaw('1')
                    ->from('academy_competition_divisions as available')
                    ->where('available.organization_id', $org)
                    ->whereColumn(
                        'available.competition_id',
                        'academy_competitions.id'
                    )
                    ->whereNotIn('available.discipline', [
                        'team_sparring',
                        'team_pattern',
                    ]);
            })
            ->orderBy('starts_at_utc')
            ->paginate(10, [
                'id',
                'title',
                'venue',
                'organizer',
                'description',
                'starts_at_utc',
                'registration_closes_at_utc',
                'timezone',
            ], 'events');

        $divisions = DB::table('academy_competition_divisions')
            ->where('organization_id', $org)
            ->whereIn(
                'competition_id',
                $events->getCollection()->pluck('id')
            )
            ->whereNotIn('discipline', [
                'team_sparring',
                'team_pattern',
            ])
            ->orderBy('id')
            ->get([
                'id',
                'competition_id',
                'name',
                'discipline',
                'minimum_age',
                'maximum_age',
                'minimum_belt',
                'maximum_belt',
                'minimum_weight_g',
                'maximum_weight_g',
                'gender',
                'fee_minor',
                'currency',
            ])
            ->groupBy('competition_id');

        $entries = $this->entries($org)
            ->join('guardians as g', 'g.id', '=', 'r.guardian_id')
            ->join('guardian_student as gs', function ($join) {
                $join->on('gs.guardian_id', '=', 'g.id')
                    ->on('gs.student_id', '=', 'r.student_id');
            })
            ->where('g.organization_id', $org)
            ->where('gs.organization_id', $org)
            ->where('g.user_id', $actor->id)
            ->where('g.is_active', true)
            ->where('gs.portal_access_enabled', true)
            ->where('r.submitted_by', $actor->id)
            ->where('s.status', 'active')
            ->whereIn('r.student_id', $children->pluck('id'))
            ->orderByDesc('r.id')
            ->paginate(
                20,
                $this->entryColumns(true),
                'registrations'
            );

        return view('academy.competitions.workflow', [
            'organization' => $organization,
            'role' => $role,
            'children' => $children,
            'events' => $events,
            'divisions' => $divisions,
            'entries' => $entries,
            'results' => $this->results($org, $entries),
            'coaches' => collect(),
            'canApply' => $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.apply'
            ),
            'canReview' => false,
            'canAssign' => false,
            'canResult' => false,
        ]);
    }

    public function staff(Request $request): View
    {
        [$actor, $organization, $role] = $this->context(
            $request,
            ['owner', 'coach'],
            'competitions.approve'
        );

        $org = (int) $organization->id;

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => [
                'nullable',
                Rule::in(['pending', 'approved', 'rejected']),
            ],
        ]);

        $query = $this->entries($org);

        if ($role === 'coach') {
            $query->whereExists(function ($query) use ($org, $actor) {
                $query->selectRaw('1')
                    ->from('academy_coach_profiles as p')
                    ->where('p.organization_id', $org)
                    ->where('p.user_id', $actor->id)
                    ->where('p.is_active', true)
                    ->whereColumn(
                        'p.id',
                        'r.assigned_coach_profile_id'
                    );
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('r.status', $filters['status']);
        }

        if (filled($filters['search'] ?? null)) {
            $term = trim($filters['search']);

            $query->where(function ($query) use ($term) {
                $query->where('s.name', 'like', '%'.$term.'%')
                    ->orWhere('c.title', 'like', '%'.$term.'%')
                    ->orWhere('d.name', 'like', '%'.$term.'%');
            });
        }

        $entries = $query->orderByDesc('r.id')
            ->paginate(
                20,
                $this->entryColumns($role === 'owner')
            )
            ->appends($request->only(['status', 'search']));

        $canAssign = $role === 'owner'
            && $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.manage'
            );

        $coaches = collect();

        if ($canAssign) {
            $coaches = DB::table('academy_coach_profiles as p')
                ->join('users as u', 'u.id', '=', 'p.user_id')
                ->where('p.organization_id', $org)
                ->where('p.is_active', true)
                ->where('u.is_active', true)
                ->where('u.must_change_password', false)
                ->whereExists(function ($query) use ($org) {
                    $query->selectRaw('1')
                        ->from('organization_memberships as m')
                        ->join(
                            'organization_user_roles as ur',
                            'ur.membership_id',
                            '=',
                            'm.id'
                        )
                        ->join('roles as roles', 'roles.id', '=', 'ur.role_id')
                        ->where('m.organization_id', $org)
                        ->where('m.is_active', true)
                        ->whereColumn('m.user_id', 'p.user_id')
                        ->where('roles.name', 'coach');
                })
                ->orderBy('u.name')
                ->get(['p.id', 'u.name']);
        }

        return view('academy.competitions.workflow', [
            'organization' => $organization,
            'role' => $role,
            'events' => collect(),
            'children' => collect(),
            'divisions' => collect(),
            'entries' => $entries,
            'results' => $this->results($org, $entries),
            'coaches' => $coaches,
            'filters' => $filters,
            'canApply' => false,
            'canAssign' => $canAssign,
            'canReview' => true,
            'canResult' => config('competitions.results_enabled', false)
                && $this->permissions->allows(
                    $actor,
                    $request->session(),
                    'competitions.record-results'
                ),
        ]);
    }

    public function apply(Request $request): RedirectResponse
    {
        [, $organization] = $this->context(
            $request,
            ['parent'],
            'competitions.apply'
        );

        $data = $request->validate([
            'competition_id' => ['required', 'integer', 'min:1'],
            'division_id' => ['required', 'integer', 'min:1'],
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

            $weight = ((int) $parts[0] * 1000)
                + (int) str_pad(
                    $parts[1] ?? '',
                    3,
                    '0'
                );

            if ($weight < 1 || $weight > 1000000) {
                throw ValidationException::withMessages([
                    'weight_kg' => 'Invalid weight.',
                ]);
            }
        }

        $this->registrations->submit(
            $request,
            (int) $organization->id,
            (int) $data['competition_id'],
            (int) $data['division_id'],
            (int) $data['student_id'],
            $weight
        );

        return redirect()
            ->route('academy.competitions.parent')
            ->with('competition_workflow', 'submitted');
    }

    public function assign(
        Request $request,
        int $registration
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner'],
            'competitions.manage'
        );

        $data = $request->validate([
            'coach_profile_id' => [
                'present', 'nullable', 'integer', 'min:1',
            ],
        ]);

        $this->registrations->assign(
            $request,
            (int) $organization->id,
            $registration,
            isset($data['coach_profile_id'])
                ? (int) $data['coach_profile_id']
                : null
        );

        return redirect()
            ->route('academy.competitions.review')
            ->with('competition_workflow', 'assigned');
    }

    public function review(
        Request $request,
        int $registration
    ): RedirectResponse {
        [, $organization] = $this->context(
            $request,
            ['owner', 'coach'],
            'competitions.approve'
        );

        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => [
                'nullable',
                'required_if:decision,rejected',
                'string',
                'max:1000',
            ],
        ]);

        $this->registrations->review(
            $request,
            (int) $organization->id,
            $registration,
            $data['decision'],
            $data['reason'] ?? null
        );

        return redirect()
            ->route('academy.competitions.review')
            ->with('competition_workflow', 'reviewed');
    }

    public function result(
        Request $request,
        int $registration
    ): RedirectResponse {
        abort_unless(
            config('competitions.results_enabled', false),
            404
        );

        [, $organization] = $this->context(
            $request,
            ['owner', 'coach'],
            'competitions.record-results'
        );

        $data = $request->validate([
            'result' => [
                'required',
                'string',
                Rule::in(array_keys(config('competitions.results'))),
            ],
        ]);

        $this->registrations->recordResult(
            $request,
            (int) $organization->id,
            $registration,
            $data['result']
        );

        return redirect()
            ->route('academy.competitions.review')
            ->with('competition_workflow', 'recorded');
    }
}
