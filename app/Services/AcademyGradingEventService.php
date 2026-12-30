<?php

namespace App\Services;

use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AcademyGradingEventService
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private AuditLogService $audit,
    ) {}

    public function create(
        Request $request,
        int $organizationId,
        array $input
    ): AcademyGradingEvent {
        return $this->authorization->manageEvent(
            $request,
            $organizationId,
            function ($organization, $actor) use ($input, $request) {
                $data = Validator::make($input, [
                    'title' => ['required', 'string', 'max:255'],
                    'venue' => ['nullable', 'string', 'max:255'],
                    'description' => ['nullable', 'string', 'max:5000'],
                    'starts_at_utc' => [
                        'required',
                        'date_format:Y-m-d H:i:s',
                    ],
                    'registration_closes_at_utc' => [
                        'required',
                        'date_format:Y-m-d H:i:s',
                    ],
                ])->validate();

                $starts = CarbonImmutable::parse(
                    $data['starts_at_utc'],
                    'UTC'
                );

                $closes = CarbonImmutable::parse(
                    $data['registration_closes_at_utc'],
                    'UTC'
                );

                if (
                    $closes->lessThanOrEqualTo(now('UTC'))
                    || $closes->greaterThanOrEqualTo($starts)
                ) {
                    throw ValidationException::withMessages([
                        'registration_closes_at_utc' => 'Registration must close in the future before the exam.',
                    ]);
                }

                $event = new AcademyGradingEvent;

                $event->forceFill([
                    'organization_id' => $organization->id,
                    'title' => $data['title'],
                    'venue' => $data['venue'] ?? null,
                    'description' => $data['description'] ?? null,
                    'starts_at_utc' => $starts->format('Y-m-d H:i:s'),
                    'registration_closes_at_utc' => $closes->format('Y-m-d H:i:s'),
                    'status' => 'draft',
                    'created_by' => $actor->id,
                ]);

                $event->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: 'event_created',
                    actor: $actor,
                    subject: $event,
                    oldValues: [],
                    newValues: [
                        'grading_event_id' => $event->getKey(),
                        'title' => $event->title,
                        'status' => $event->status,
                        'starts_at_utc' => $event->getRawOriginal('starts_at_utc'),
                        'registration_closes_at_utc' => $event->getRawOriginal(
                            'registration_closes_at_utc'
                        ),
                    ],
                    request: $request,
                    organizationId: (int) $organization->getKey(),
                );

                return $event;
            }
        );
    }

    public function publish(
        Request $request,
        int $organizationId,
        int $eventId
    ): AcademyGradingEvent {
        return $this->authorization->manageEvent(
            $request,
            $organizationId,
            function ($organization, $actor) use ($eventId, $request) {
                $event = AcademyGradingEvent::query()
                    ->forOrganization((int) $organization->id)
                    ->whereKey($eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless($event->status === 'draft', 409);

                $deadline = CarbonImmutable::parse(
                    $event->registration_closes_at_utc,
                    'UTC'
                );

                $starts = CarbonImmutable::parse(
                    $event->starts_at_utc,
                    'UTC'
                );

                abort_unless(
                    $deadline->greaterThan(now('UTC'))
                    && $starts->greaterThan($deadline),
                    422,
                    'Invalid examination schedule.'
                );

                abort_unless(
                    AcademyGradingRule::query()
                        ->forOrganization((int) $organization->id)
                        ->where('grading_event_id', $event->id)
                        ->exists(),
                    422,
                    'At least one grading rule is required.'
                );

                $event->forceFill([
                    'status' => 'published',
                ])->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: 'event_published',
                    actor: $actor,
                    subject: $event,
                    oldValues: ['status' => 'draft'],
                    newValues: [
                        'grading_event_id' => $event->getKey(),
                        'status' => $event->status,
                    ],
                    request: $request,
                    organizationId: (int) $organization->getKey(),
                );

                return $event;
            }
        );
    }

    public function closeRegistration(
        Request $request,
        int $organizationId,
        int $eventId
    ): AcademyGradingEvent {
        return $this->authorization->manageEvent(
            $request,
            $organizationId,
            function ($organization, $actor) use ($eventId, $request) {
                $event = AcademyGradingEvent::query()
                    ->forOrganization((int) $organization->id)
                    ->whereKey($eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $event->status === 'published',
                    409
                );

                $event->forceFill([
                    'status' => 'registration_closed',
                ])->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: 'registration_closed',
                    actor: $actor,
                    subject: $event,
                    oldValues: ['status' => 'published'],
                    newValues: [
                        'grading_event_id' => $event->getKey(),
                        'status' => $event->status,
                    ],
                    request: $request,
                    organizationId: (int) $organization->getKey(),
                );

                return $event;
            }
        );
    }
}
