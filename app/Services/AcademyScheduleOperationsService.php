<?php

namespace App\Services;

use App\Models\AcademyClassSession;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyScheduleOperationsService
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private AcademyCoachingService $coaching,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    public function repeat(
        Request $request,
        array $data
    ): void {
        [$actor, $organizationId] =
            $this->authorization->scheduler(
                $request,
                (int) $data['organization_id']
            );

        $this->transaction->run(
            $actor,
            function (
                Organization $academy,
                User $fresh
            ) use (
                $request,
                $data,
                $organizationId
            ) {
                $this->authorization->scheduler(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $academy->id === $organizationId,
                    403
                );

                $weeks = (int) $data['weeks'];

                abort_unless(
                    $weeks >= 1 && $weeks <= 12,
                    422
                );

                $start = CarbonImmutable::createFromFormat(
                    '!Y-m-d\TH:i',
                    $data['starts_at'],
                    $academy->timezone
                );

                $end = CarbonImmutable::createFromFormat(
                    '!Y-m-d\TH:i',
                    $data['ends_at'],
                    $academy->timezone
                );

                abort_unless(
                    $start->format('Y-m-d\TH:i') === $data['starts_at']
                    && $end->format('Y-m-d\TH:i') === $data['ends_at']
                    && $end->greaterThan($start)
                    && $start->greaterThan(now()),
                    422
                );

                for ($week = 0; $week < $weeks; $week++) {
                    $this->coaching->schedule(
                        $request,
                        array_replace($data, [
                            'starts_at' => $start->addWeeks($week)
                                ->format('Y-m-d\TH:i'),
                            'ends_at' => $end->addWeeks($week)
                                ->format('Y-m-d\TH:i'),
                        ])
                    );
                }

                $this->audit->record(
                    module: 'schedule_operations',
                    action: 'series_created',
                    actor: $fresh,
                    newValues: [
                        'class_count' => $weeks,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function closeDate(
        Request $request,
        int $submittedOrganization,
        string $date,
        string $reason,
        array $keepSessionIds = []
    ): void {
        [$actor, $organizationId] =
            $this->authorization->scheduler(
                $request,
                $submittedOrganization
            );

        $this->transaction->run(
            $actor,
            function (
                Organization $academy,
                User $fresh
            ) use (
                $request,
                $organizationId,
                $date,
                $reason,
                $keepSessionIds
            ) {
                $this->authorization->scheduler(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $academy->id === $organizationId,
                    403
                );

                $local = CarbonImmutable::createFromFormat(
                    '!Y-m-d',
                    $date,
                    $academy->timezone
                );

                abort_if(
                    $local->format('Y-m-d')
                        < CarbonImmutable::now(
                            $academy->timezone
                        )->format('Y-m-d'),
                    422
                );

                $start = $local->utc()
                    ->format('Y-m-d H:i:s');

                $end = $local->addDay()->utc()
                    ->format('Y-m-d H:i:s');

                $table = DB::table('academy_closures');

                $existing = $table
                    ->where('organization_id', $organizationId)
                    ->where('closure_date', $date)
                    ->first();

                abort_if(
                    $existing && $existing->is_active,
                    409
                );

                $sessions = AcademyClassSession::query()
                    ->where('organization_id', $organizationId)
                    ->where('status', 'scheduled')
                    ->where('starts_at_utc', '<', $end)
                    ->where('ends_at_utc', '>', $start)
                    ->lockForUpdate()
                    ->get();

                foreach ($sessions as $session) {
                    abort_if(
                        CarbonImmutable::parse(
                            $session->starts_at_utc,
                            'UTC'
                        )->lessThanOrEqualTo(now()),
                        409,
                        'Closure overlaps a class that has started.'
                    );
                }

                $keepIds = collect($keepSessionIds)
                    ->map(fn ($value) => (int) $value)
                    ->unique()
                    ->values();

                $availableIds = $sessions
                    ->pluck('id')
                    ->map(fn ($value) => (int) $value);

                abort_unless(
                    $keepIds->diff($availableIds)->isEmpty(),
                    422,
                    'Selected classes must belong to this academy and date.'
                );

                $cancelledCount = 0;

                foreach ($sessions as $session) {
                    if ($keepIds->containsStrict((int) $session->id)) {
                        $this->audit->record(
                            module: 'schedule_operations',
                            action: 'closure_exception_created',
                            actor: $fresh,
                            subject: $session,
                            newValues: [
                                'session_id' => $session->id,
                                'reason' => $reason,
                            ],
                            request: $request,
                            organizationId: $organizationId
                        );

                        continue;
                    }

                    $cancelledCount++;

                    // Reuse the existing student and teaching
                    // history protection. Any failure rolls back
                    // the entire closure operation.
                    $this->coaching->cancel(
                        $request,
                        (int) $session->id,
                        $organizationId,
                        $reason
                    );
                }

                $values = [
                    'reason' => $reason,
                    'is_active' => true,
                    'updated_by' => $fresh->id,
                    'updated_at' => now(),
                ];

                if ($existing) {
                    $table->where(
                        'id',
                        $existing->id
                    )->update($values);
                } else {
                    $table->insert(
                        array_merge($values, [
                            'organization_id' => $organizationId,
                            'closure_date' => $date,
                            'created_at' => now(),
                        ])
                    );
                }

                $this->audit->record(
                    module: 'schedule_operations',
                    action: 'closure_created',
                    actor: $fresh,
                    newValues: [
                        'closure_date' => $date,
                        'reason' => $reason,
                        'class_count' => $cancelledCount,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function reopen(
        Request $request,
        int $submittedOrganization,
        int $closureId
    ): void {
        [$actor, $organizationId] =
            $this->authorization->scheduler(
                $request,
                $submittedOrganization
            );

        $this->transaction->run(
            $actor,
            function (
                Organization $academy,
                User $fresh
            ) use (
                $request,
                $organizationId,
                $closureId
            ) {
                $this->authorization->scheduler(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $academy->id === $organizationId,
                    403
                );

                $closure = DB::table('academy_closures')
                    ->where('organization_id', $organizationId)
                    ->where('id', $closureId)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                abort_unless($closure, 404);

                DB::table('academy_closures')
                    ->where('id', $closureId)
                    ->where('organization_id', $organizationId)
                    ->update([
                        'is_active' => false,
                        'updated_by' => $fresh->id,
                        'updated_at' => now(),
                    ]);

                $this->audit->record(
                    module: 'schedule_operations',
                    action: 'closure_reopened',
                    actor: $fresh,
                    newValues: [
                        'closure_date' => $closure->closure_date,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function reschedule(
        Request $request,
        int $sessionId,
        array $data
    ): void {
        [$actor, $organizationId] =
            $this->authorization->scheduler(
                $request,
                (int) $data['organization_id']
            );

        $this->transaction->run(
            $actor,
            function (
                Organization $academy,
                User $fresh
            ) use (
                $request,
                $sessionId,
                $data,
                $organizationId
            ) {
                $this->authorization->scheduler(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $academy->id === $organizationId,
                    403
                );

                $original = AcademyClassSession::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($sessionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $original->status === 'scheduled'
                    && CarbonImmutable::parse(
                        $original->starts_at_utc,
                        'UTC'
                    )->greaterThan(now()),
                    409
                );

                $newStart =
                    CarbonImmutable::createFromFormat(
                        '!Y-m-d\TH:i',
                        $data['starts_at'],
                        $academy->timezone
                    );

                abort_unless(
                    $newStart->greaterThan(now()),
                    422
                );

                $this->coaching->cancel(
                    $request,
                    $sessionId,
                    $organizationId,
                    $data['reason']
                );

                $replacement = $this->coaching->schedule(
                    $request,
                    $data
                );

                DB::table('academy_class_reschedules')
                    ->insert([
                        'organization_id' => $organizationId,
                        'original_session_id' => $sessionId,
                        'replacement_session_id' => $replacement->id,
                        'created_by' => $fresh->id,
                        'reason' => $data['reason'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                $this->audit->record(
                    module: 'schedule_operations',
                    action: 'class_rescheduled',
                    actor: $fresh,
                    subject: $replacement,
                    newValues: [
                        'session_id' => $sessionId,
                        'replacement_session_id' => $replacement->id,
                        'reason' => $data['reason'],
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
        [, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            in_array($role, ['owner', 'admin'], true),
            403
        );

        $coaching = $this->coaching->overview($request);

        return [
            'academy' => $coaching['academy'],
            'role' => $role,
            'coaches' => $coaching['scheduleCoaches'],
            'closures' => DB::table('academy_closures')
                ->where('organization_id', $organizationId)
                ->latest('closure_date')
                ->paginate(30, ['*'], 'closures_page'),
            'upcoming' => AcademyClassSession::query()
                ->where('organization_id', $organizationId)
                ->where('status', 'scheduled')
                ->where(
                    'starts_at_utc',
                    '>',
                    CarbonImmutable::now('UTC')
                        ->format('Y-m-d H:i:s')
                )->select([
                    'id',
                    'title',
                    'starts_at_utc',
                    'ends_at_utc',
                ])->orderBy('starts_at_utc')
                ->limit(100)
                ->get(),
        ];
    }
}
