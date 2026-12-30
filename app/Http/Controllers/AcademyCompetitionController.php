<?php

namespace App\Http\Controllers;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionDivision;
use App\Services\AcademyCompetitionAuthorization;
use App\Services\AcademyCompetitionService;
use App\Services\OrganizationAuthorization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AcademyCompetitionController extends Controller
{
    public function __construct(
        private AcademyCompetitionAuthorization $authorization,
        private AcademyCompetitionService $competitions,
        private OrganizationAuthorization $permissions
    ) {}

    private function context(
        Request $request,
        bool $financial = false
    ): array {
        abort_unless(
            config('competitions.management_enabled', false),
            404
        );

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && ! $request->session()->exists(config('platform.session_key'))
            && $request->user(),
            403
        );

        $organization = $request->attributes->get('organization');

        abort_unless(
            $organization
            && $organization->is_active
            && (int) $organization->id > 0
            && $request->attributes->get('organization_id')
                === (int) $organization->id,
            403
        );

        [$actor, $role] = $this->authorization->authorize(
            $request,
            (int) $organization->id,
            $financial
        );

        abort_unless(
            $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper()
            && $request->attributes->get('active_role') === $role
            && $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.view'
            ),
            403
        );

        abort_unless(
            Schema::hasColumn(
                'academy_competition_divisions',
                'team_fee_mode'
            ),
            503
        );

        if (! $request->isMethod('GET')) {
            $request->validate([
                'organization_id' => [
                    'required',
                    'integer',
                    'min:1',
                ],
            ]);

            abort_unless(
                (int) $request->input('organization_id')
                    === (int) $organization->id,
                403
            );
        }

        return [$organization, $role];
    }

    public function index(Request $request): View
    {
        [$organization, $role] = $this->context($request);

        $organizationId = (int) $organization->id;

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => [
                'nullable',
                Rule::in([
                    'draft',
                    'published',
                    'registration_closed',
                ]),
            ],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $base = AcademyCompetition::query()
            ->where('organization_id', $organizationId);

        $summary = (clone $base)
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $events = (clone $base)
            ->when(
                filled($filters['search'] ?? null),
                function ($query) use ($filters) {
                    $term = trim($filters['search']);

                    $query->where(function ($query) use ($term) {
                        $query->where('title', 'like', '%'.$term.'%')
                            ->orWhere('venue', 'like', '%'.$term.'%')
                            ->orWhere('organizer', 'like', '%'.$term.'%');
                    });
                }
            )
            ->when(
                filled($filters['status'] ?? null),
                fn ($query) => $query->where(
                    'status',
                    $filters['status']
                )
            )
            ->orderByDesc('starts_at_utc')
            ->orderByDesc('id')
            ->paginate(10)
            ->appends($request->only(['search', 'status']));

        $columns = [
            'id',
            'competition_id',
            'discipline',
            'name',
            'minimum_age',
            'maximum_age',
            'minimum_belt',
            'maximum_belt',
            'minimum_weight_g',
            'maximum_weight_g',
            'gender',
        ];

        if ($role === 'owner') {
            $columns = array_merge($columns, [
                'currency',
                'fee_minor',
                'team_fee_mode',
            ]);
        }

        $divisions = AcademyCompetitionDivision::query()
            ->where('organization_id', $organizationId)
            ->whereIn(
                'competition_id',
                $events->getCollection()->pluck('id')
            )
            ->orderBy('id')
            ->get($columns)
            ->groupBy('competition_id');

        return view('academy.competitions.index', [
            'organization' => $organization,
            'role' => $role,
            'events' => $events,
            'summary' => $summary,
            'divisions' => $divisions,
            'filters' => $filters,
            'belts' => config('academy.belts', []),
            'disciplines' => config('competitions.disciplines', []),
            'feeModes' => config('competitions.team_fee_modes', []),
            'teamFinance' => config(
                'competitions.team_finance_enabled',
                false
            ),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$organization] = $this->context($request);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'organizer' => ['nullable', 'string', 'max:255'],
            'venue' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'competition_date' => ['required', 'date_format:Y-m-d'],
            'competition_time' => ['required', 'date_format:H:i'],
            'deadline_date' => ['required', 'date_format:Y-m-d'],
            'deadline_time' => ['required', 'date_format:H:i'],
        ]);

        $this->competitions->create(
            $request,
            (int) $organization->id,
            $data
        );

        return redirect()
            ->route('academy.competitions.index')
            ->with('competition_success', 'created');
    }

    private function scaled(
        string $value,
        int $precision,
        string $field
    ): int {
        if (! preg_match(
            '/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,'.$precision.'})?\z/',
            $value
        )) {
            throw ValidationException::withMessages([
                $field => 'Invalid numeric value.',
            ]);
        }

        $parts = explode('.', $value);

        return ((int) $parts[0] * (10 ** $precision))
            + (int) str_pad(
                $parts[1] ?? '',
                $precision,
                '0'
            );
    }

    public function division(
        Request $request,
        int $competition
    ): RedirectResponse {
        [$organization] = $this->context($request, true);

        $data = $request->validate([
            'discipline' => [
                'required',
                'string',
                Rule::in(array_keys(config('competitions.disciplines'))),
            ],
            'name' => ['required', 'string', 'max:150'],
            'minimum_age' => ['nullable', 'integer', 'min:0', 'max:150'],
            'maximum_age' => ['nullable', 'integer', 'min:0', 'max:150'],
            'gender' => ['nullable', 'string', 'in:male,female'],
            'minimum_belt' => ['nullable', 'string', 'max:80'],
            'maximum_belt' => ['nullable', 'string', 'max:80'],
            'minimum_weight_kg' => [
                'nullable', 'string', 'max:10',
            ],
            'maximum_weight_kg' => [
                'nullable', 'string', 'max:10',
            ],
            'fee_rm' => ['required', 'string', 'max:10'],
            'team_fee_mode' => [
                'nullable',
                'string',
                Rule::in(array_keys(config('competitions.team_fee_modes'))),
            ],
        ]);

        $isTeam = in_array(
            $data['discipline'],
            ['team_sparring', 'team_pattern'],
            true
        );

        $data['fee_minor'] = $this->scaled(
            $data['fee_rm'],
            2,
            'fee_rm'
        );

        $data['currency'] = 'MYR';

        if ($isTeam && $data['fee_minor'] > 0) {
            abort_unless(
                config('competitions.team_finance_enabled', false),
                404
            );

            if (empty($data['team_fee_mode'])) {
                throw ValidationException::withMessages([
                    'team_fee_mode' => 'Select a team billing mode.',
                ]);
            }
        }

        foreach (['minimum', 'maximum'] as $bound) {
            $field = $bound.'_weight_kg';

            $data[$bound.'_weight_g'] =
                filled($data[$field] ?? null)
                    ? $this->scaled($data[$field], 3, $field)
                    : null;

            unset($data[$field]);
        }

        unset($data['fee_rm']);

        $this->competitions->addDivision(
            $request,
            (int) $organization->id,
            $competition,
            $data
        );

        return redirect()
            ->route('academy.competitions.index')
            ->with('competition_success', 'division');
    }

    public function publish(
        Request $request,
        int $competition
    ): RedirectResponse {
        [$organization] = $this->context($request);

        $this->competitions->publish(
            $request,
            (int) $organization->id,
            $competition
        );

        return redirect()
            ->route('academy.competitions.index')
            ->with('competition_success', 'published');
    }

    public function close(
        Request $request,
        int $competition
    ): RedirectResponse {
        [$organization] = $this->context($request);

        $this->competitions->closeRegistration(
            $request,
            (int) $organization->id,
            $competition
        );

        return redirect()
            ->route('academy.competitions.index')
            ->with('competition_success', 'closed');
    }
}
