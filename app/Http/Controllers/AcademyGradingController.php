<?php

namespace App\Http\Controllers;

use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use App\Services\AcademyGradingAuthorization;
use App\Services\AcademyGradingEventService;
use App\Services\AcademyGradingRuleService;
use App\Services\OrganizationAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AcademyGradingController extends Controller
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private AcademyGradingEventService $events,
        private AcademyGradingRuleService $rules,
        private OrganizationAuthorization $permissions
    ) {}

    private function context(
        Request $request,
        string $permission = 'grading.view',
        array $roles = ['owner', 'admin']
    ): array {
        abort_unless(
            config('grading.management_enabled', false),
            404
        );

        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            in_array($role, $roles, true)
            && $this->permissions->allows(
                $actor,
                $request->session(),
                $permission
            ),
            403
        );

        $organization = $request->attributes->get(
            'organization'
        );

        abort_unless(
            $organization
            && $organization->is_active
            && (int) $organization->id === $organizationId,
            403
        );

        return [
            $actor,
            $organization,
            $role,
        ];
    }

    private function writeContext(
        Request $request,
        array $roles = ['owner', 'admin']
    ): array {
        $context = $this->context(
            $request,
            'grading.manage',
            $roles
        );

        $request->validate([
            'organization_id' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);

        abort_unless(
            (int) $request->input('organization_id')
                === (int) $context[1]->id,
            403
        );

        return $context;
    }

    public function index(Request $request): View
    {
        [$actor, $organization, $role] =
            $this->context($request);

        $organizationId = (int) $organization->id;

        $gradingFilters = $request->validate([
            'search' => [
                'nullable',
                'string',
                'max:100',
            ],
            'exam_date' => [
                'nullable',
                'string',
                'date_format:Y-m-d',
            ],
            'exam_status' => [
                'nullable',
                'string',
                'in:draft,published,registration_closed',
            ],
        ]);

        $eventQuery = AcademyGradingEvent::query()
            ->forOrganization($organizationId);

        $search = trim($gradingFilters['search'] ?? '');

        if ($search !== '') {
            $escaped = str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                $search
            );

            $eventQuery->whereRaw(
                "title LIKE ? ESCAPE '!'",
                ['%'.$escaped.'%']
            );
        }

        if (! empty($gradingFilters['exam_status'])) {
            $eventQuery->where(
                'status',
                $gradingFilters['exam_status']
            );
        }

        if (! empty($gradingFilters['exam_date'])) {
            $day = CarbonImmutable::createFromFormat(
                '!Y-m-d',
                $gradingFilters['exam_date'],
                $organization->timezone
            );

            if (
                ! $day
                || $day->format('Y-m-d')
                    !== $gradingFilters['exam_date']
            ) {
                throw ValidationException::withMessages([
                    'exam_date' => 'Invalid examination date.',
                ]);
            }

            $eventQuery
                ->where(
                    'starts_at_utc',
                    '>=',
                    $day->utc()->format('Y-m-d H:i:s')
                )
                ->where(
                    'starts_at_utc',
                    '<',
                    $day->addDay()->utc()->format('Y-m-d H:i:s')
                );
        }

        $events = $eventQuery
            ->orderByDesc('starts_at_utc')
            ->orderByDesc('id')
            ->paginate(12)
            ->appends($gradingFilters);

        $eventIds = $events->getCollection()
            ->pluck('id');

        $ruleQuery = AcademyGradingRule::query()
            ->forOrganization($organizationId)
            ->whereIn('grading_event_id', $eventIds);

        $ruleColumns = [
            'id',
            'grading_event_id',
            'from_belt_rank',
            'from_dan',
            'to_belt_rank',
            'to_dan',
            'minimum_attendance',
            'attendance_lookback_days',
        ];

        if ($role === 'owner') {
            $ruleColumns[] = 'fee_minor';
            $ruleColumns[] = 'currency';
        }

        $rules = $ruleQuery
            ->get($ruleColumns)
            ->groupBy('grading_event_id');

        $summary = AcademyGradingEvent::query()
            ->forOrganization($organizationId)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $canManage = $this->permissions->allows(
            $actor,
            $request->session(),
            'grading.manage'
        );

        return view('academy.grading.index', [
            'events' => $events,
            'gradingFilters' => $gradingFilters,
            'rules' => $rules,
            'organization' => $organization,
            'role' => $role,
            'summary' => $summary,
            'canManage' => $canManage,
            'belts' => config('academy.belts', []),
            'timezone' => $organization->timezone,
        ]);
    }

    private function normalizeGradingSchedule(
        Request $request
    ): void {
        $splitFields = [
            'examination_date',
            'examination_time',
            'registration_deadline_date',
            'registration_deadline_time',
        ];

        if (! $request->hasAny($splitFields)) {
            return;
        }

        if (
            $request->has('starts_at')
            || $request->has('registration_closes_at')
        ) {
            throw ValidationException::withMessages([
                'examination_date' => 'Submit only one examination schedule.',
            ]);
        }

        $schedule = $request->validate([
            'examination_date' => [
                'required',
                'string',
                'date_format:Y-m-d',
            ],
            'examination_time' => [
                'required',
                'string',
                'date_format:H:i',
            ],
            'registration_deadline_date' => [
                'required',
                'string',
                'date_format:Y-m-d',
            ],
            'registration_deadline_time' => [
                'required',
                'string',
                'date_format:H:i',
            ],
        ]);

        $startsAt = $schedule['examination_date']
            .'T'.$schedule['examination_time'];

        $registrationClosesAt =
            $schedule['registration_deadline_date']
            .'T'.$schedule['registration_deadline_time'];

        if ($registrationClosesAt >= $startsAt) {
            throw ValidationException::withMessages([
                'registration_deadline_date' => 'Registration must close before the examination.',
            ]);
        }

        $request->merge([
            'starts_at' => $startsAt,
            'registration_closes_at' => $registrationClosesAt,
        ]);
    }

    public function store(
        Request $request
    ): RedirectResponse {
        [, $organization] = $this->writeContext($request);

        $this->normalizeGradingSchedule($request);

        $input = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'venue' => ['nullable', 'string', 'max:255'],
            'description' => [
                'nullable',
                'string',
                'max:5000',
            ],
            'starts_at' => [
                'required',
                'date_format:Y-m-d\TH:i',
            ],
            'registration_closes_at' => [
                'required',
                'date_format:Y-m-d\TH:i',
            ],
        ]);

        foreach ([
            'starts_at',
            'registration_closes_at',
        ] as $field) {
            $local = CarbonImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $input[$field],
                $organization->timezone
            );

            if (
                ! $local
                || $local->format('Y-m-d\TH:i') !== $input[$field]
            ) {
                throw ValidationException::withMessages([
                    $field => 'Invalid local examination time.',
                ]);
            }

            $input[$field.'_utc'] = $local
                ->utc()
                ->format('Y-m-d H:i:s');

            unset($input[$field]);
        }

        $this->events->create(
            $request,
            (int) $organization->id,
            $input
        );

        return redirect()
            ->route('academy.grading.index')
            ->with('grading_status', 'created');
    }

    public function storeRule(
        Request $request,
        int $event
    ): RedirectResponse {
        [, $organization] = $this->writeContext(
            $request,
            ['owner']
        );

        $input = $request->validate([
            'from_belt_rank' => ['required', 'string'],
            'to_belt_rank' => ['required', 'string'],
            'from_dan' => ['required', 'integer', 'between:0,10'],
            'to_dan' => ['required', 'integer', 'between:0,10'],
            'minimum_attendance' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'attendance_lookback_days' => [
                'nullable',
                'integer',
                'min:1',
            ],
            'fee' => [
                'required',
                'string',
                'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            ],
        ]);

        $parts = explode('.', $input['fee'], 2);

        $input['fee_minor'] =
            ((int) $parts[0] * 100)
            + (int) str_pad(
                $parts[1] ?? '',
                2,
                '0'
            );

        unset($input['fee']);

        $input['currency'] = 'MYR';

        $this->rules->create(
            $request,
            (int) $organization->id,
            $event,
            $input
        );

        return redirect()
            ->route('academy.grading.index')
            ->with('grading_status', 'rule_created');
    }

    public function publish(
        Request $request,
        int $event
    ): RedirectResponse {
        [, $organization] = $this->writeContext($request);

        $this->events->publish(
            $request,
            (int) $organization->id,
            $event
        );

        return redirect()
            ->route('academy.grading.index')
            ->with('grading_status', 'published');
    }

    public function close(
        Request $request,
        int $event
    ): RedirectResponse {
        [, $organization] = $this->writeContext($request);

        $this->events->closeRegistration(
            $request,
            (int) $organization->id,
            $event
        );

        return redirect()
            ->route('academy.grading.index')
            ->with('grading_status', 'closed');
    }
}
