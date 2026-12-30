<?php

namespace App\Services;

use App\Models\AcademyCompetition;
use App\Models\AcademyCompetitionDivision;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcademyCompetitionService
{
    public function __construct(
        private AcademyCompetitionAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([
            $field => $message,
        ]);
    }

    private function localTime(
        string $date,
        string $time,
        string $timezone
    ): CarbonImmutable {
        $value = $date.' '.$time;

        $local = CarbonImmutable::createFromFormat(
            '!Y-m-d H:i',
            $value,
            $timezone
        );

        if (! $local || $local->format('Y-m-d H:i') !== $value) {
            $this->invalid('competition_date', 'Invalid local time.');
        }

        return $local->utc();
    }

    public function create(
        Request $request,
        int $organizationId,
        array $input
    ): AcademyCompetition {
        return $this->authorization->write(
            $request,
            $organizationId,
            false,
            function ($organization, $actor) use ($input, $request) {
                $data = Validator::make($input, [
                    'title' => ['required', 'string', 'max:255'],
                    'organizer' => ['nullable', 'string', 'max:255'],
                    'venue' => ['nullable', 'string', 'max:255'],
                    'description' => ['nullable', 'string', 'max:5000'],
                    'competition_date' => ['required', 'date_format:Y-m-d'],
                    'competition_time' => ['required', 'date_format:H:i'],
                    'deadline_date' => ['required', 'date_format:Y-m-d'],
                    'deadline_time' => ['required', 'date_format:H:i'],
                ])->validate();

                $starts = $this->localTime(
                    $data['competition_date'],
                    $data['competition_time'],
                    $organization->timezone
                );

                $closes = $this->localTime(
                    $data['deadline_date'],
                    $data['deadline_time'],
                    $organization->timezone
                );

                if (
                    $closes->lessThanOrEqualTo(now('UTC'))
                    || $closes->greaterThanOrEqualTo($starts)
                ) {
                    $this->invalid(
                        'deadline_date',
                        'Registration must close before the competition and after the current time.'
                    );
                }

                $competition = new AcademyCompetition;

                $competition->forceFill([
                    'organization_id' => $organization->id,
                    'title' => trim($data['title']),
                    'organizer' => $data['organizer'] ?? null,
                    'venue' => $data['venue'] ?? null,
                    'description' => $data['description'] ?? null,
                    'timezone' => $organization->timezone,
                    'starts_at_utc' => $starts->format('Y-m-d H:i:s'),
                    'registration_closes_at_utc' => $closes->format('Y-m-d H:i:s'),
                    'status' => 'draft',
                    'created_by' => $actor->id,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'competitions',
                    action: 'competition_created',
                    actor: $actor,
                    subject: $competition,
                    newValues: [
                        'competition_id' => $competition->id,
                        'title' => $competition->title,
                        'status' => 'draft',
                        'starts_at_utc' => $competition->starts_at_utc,
                        'registration_closes_at_utc' => $competition->registration_closes_at_utc,
                    ],
                    request: $request,
                    organizationId: (int) $organization->id
                );

                return $competition;
            }
        );
    }

    private function lockedCompetition(
        int $organizationId,
        int $competitionId
    ): AcademyCompetition {
        return AcademyCompetition::query()
            ->where('organization_id', $organizationId)
            ->whereKey($competitionId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function addDivision(
        Request $request,
        int $organizationId,
        int $competitionId,
        array $input
    ): AcademyCompetitionDivision {
        return $this->authorization->write(
            $request,
            $organizationId,
            true,
            function ($organization, $actor) use (
                $request,
                $competitionId,
                $input
            ) {
                $competition = $this->lockedCompetition(
                    (int) $organization->id,
                    $competitionId
                );

                if (! $competition->isDraft()) {
                    $this->invalid(
                        'competition_id',
                        'Published competition divisions are locked.'
                    );
                }

                $belts = array_keys(config('academy.belts', []));

                $data = Validator::make($input, [
                    'discipline' => [
                        'required',
                        'string',
                        Rule::in(array_keys(
                            config('competitions.disciplines', [])
                        )),
                    ],
                    'name' => ['required', 'string', 'max:150'],
                    'minimum_age' => ['nullable', 'integer', 'min:0', 'max:150'],
                    'maximum_age' => ['nullable', 'integer', 'min:0', 'max:150'],
                    'gender' => ['nullable', Rule::in(['male', 'female'])],
                    'minimum_belt' => ['nullable', Rule::in($belts)],
                    'maximum_belt' => ['nullable', Rule::in($belts)],
                    'minimum_weight_g' => [
                        'nullable', 'integer', 'min:1', 'max:1000000',
                    ],
                    'maximum_weight_g' => [
                        'nullable', 'integer', 'min:1', 'max:1000000',
                    ],
                    'fee_minor' => [
                        'required', 'integer', 'min:0', 'max:99999999',
                    ],
                    'currency' => ['required', 'in:MYR'],
                ])->validate();

                $data['name'] = trim($data['name']);

                $isTeam = in_array(
                    $data['discipline'],
                    ['team_sparring', 'team_pattern'],
                    true
                );

                $mode = $input['team_fee_mode'] ?? null;

                if (! $isTeam && $mode !== null) {
                    $this->invalid(
                        'team_fee_mode',
                        'Individual events cannot use team billing.'
                    );
                }

                if ($isTeam) {
                    if ((int) $data['fee_minor'] === 0 && $mode === null) {
                        $mode = 'free';
                    }

                    if (
                        $mode !== null
                        && ! in_array(
                            $mode,
                            ['free', 'per_player', 'team_split', 'team_single'],
                            true
                        )
                    ) {
                        $this->invalid(
                            'team_fee_mode',
                            'Invalid team billing mode.'
                        );
                    }

                    if (
                        ($mode === 'free' && (int) $data['fee_minor'] !== 0)
                        || (
                            $mode !== null
                            && $mode !== 'free'
                            && (int) $data['fee_minor'] === 0
                        )
                    ) {
                        $this->invalid(
                            'team_fee_mode',
                            'Team fee mode and amount do not match.'
                        );
                    }

                    if (
                        config('competitions.team_finance_enabled', false)
                        && $mode === null
                    ) {
                        $this->invalid(
                            'team_fee_mode',
                            'Select a team billing mode.'
                        );
                    }

                    $data['team_fee_mode'] = $mode;
                }

                foreach (['age', 'weight_g'] as $field) {
                    $min = $data['minimum_'.$field] ?? null;
                    $max = $data['maximum_'.$field] ?? null;

                    if ($min !== null && $max !== null && $min > $max) {
                        $this->invalid(
                            'maximum_'.$field,
                            'The maximum must not be less than the minimum.'
                        );
                    }
                }

                if (
                    isset($data['minimum_belt'], $data['maximum_belt'])
                    && array_search($data['minimum_belt'], $belts, true)
                        > array_search($data['maximum_belt'], $belts, true)
                ) {
                    $this->invalid('maximum_belt', 'Invalid belt range.');
                }

                if (
                    AcademyCompetitionDivision::query()
                        ->where('organization_id', $organization->id)
                        ->where('competition_id', $competition->id)
                        ->where('name', $data['name'])
                        ->exists()
                ) {
                    $this->invalid('name', 'This division already exists.');
                }

                $division = new AcademyCompetitionDivision;

                $division->forceFill(array_merge($data, [
                    'organization_id' => $organization->id,
                    'competition_id' => $competition->id,
                    'created_by' => $actor->id,
                ]))->saveOrFail();

                $this->audit->record(
                    module: 'competitions',
                    action: 'division_created',
                    actor: $actor,
                    subject: $division,
                    newValues: array_merge($data, [
                        'competition_id' => $competition->id,
                        'division_id' => $division->id,
                    ]),
                    request: $request,
                    organizationId: (int) $organization->id
                );

                return $division;
            }
        );
    }

    public function publish(
        Request $request,
        int $organizationId,
        int $competitionId
    ): AcademyCompetition {
        return $this->transition(
            $request,
            $organizationId,
            $competitionId,
            true
        );
    }

    public function closeRegistration(
        Request $request,
        int $organizationId,
        int $competitionId
    ): AcademyCompetition {
        return $this->transition(
            $request,
            $organizationId,
            $competitionId,
            false
        );
    }

    private function transition(
        Request $request,
        int $organizationId,
        int $competitionId,
        bool $publish
    ): AcademyCompetition {
        return $this->authorization->write(
            $request,
            $organizationId,
            false,
            function ($organization, $actor) use (
                $request,
                $competitionId,
                $publish
            ) {
                $competition = $this->lockedCompetition(
                    (int) $organization->id,
                    $competitionId
                );

                $oldStatus = $competition->status;

                if ($publish) {
                    if (! $competition->isDraft()) {
                        $this->invalid('status', 'Only drafts can be published.');
                    }

                    if (
                        CarbonImmutable::parse(
                            $competition->registration_closes_at_utc,
                            'UTC'
                        )->lessThanOrEqualTo(now('UTC'))
                    ) {
                        $this->invalid(
                            'status',
                            'Registration deadline has passed.'
                        );
                    }

                    if (
                        ! AcademyCompetitionDivision::query()
                            ->where('organization_id', $organization->id)
                            ->where('competition_id', $competition->id)
                            ->exists()
                    ) {
                        $this->invalid(
                            'division',
                            'At least one division is required.'
                        );
                    }

                    $competition->forceFill([
                        'status' => 'published',
                        'published_by' => $actor->id,
                        'published_at' => now('UTC')->format('Y-m-d H:i:s'),
                    ]);
                } else {
                    if (! $competition->isPublished()) {
                        $this->invalid(
                            'status',
                            'Only published competitions may close.'
                        );
                    }

                    $competition->forceFill([
                        'status' => 'registration_closed',
                        'closed_by' => $actor->id,
                        'closed_at' => now('UTC')->format('Y-m-d H:i:s'),
                    ]);
                }

                $competition->saveOrFail();

                $this->audit->record(
                    module: 'competitions',
                    action: $publish
                        ? 'competition_published'
                        : 'registration_closed',
                    actor: $actor,
                    subject: $competition,
                    oldValues: ['status' => $oldStatus],
                    newValues: [
                        'competition_id' => $competition->id,
                        'status' => $competition->status,
                    ],
                    request: $request,
                    organizationId: (int) $organization->id
                );

                return $competition;
            }
        );
    }
}
