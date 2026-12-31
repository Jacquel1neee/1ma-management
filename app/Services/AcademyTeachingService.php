<?php

namespace App\Services;

use App\Models\AcademyClassSession;
use App\Models\AcademyCoachProfile;
use App\Models\AcademyTeachingRecord;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyTeachingService
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    public function submit(
        Request $request,
        int $sessionId,
        int $submittedOrganization,
        ?string $reason
    ): void {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless(
            $role === 'coach'
            && $organizationId === $submittedOrganization,
            403
        );

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $sessionId,
                $organizationId,
                $reason
            ) {
                [, $currentId, $currentRole] =
                    $this->authorization->context($request);

                abort_unless(
                    $currentRole === 'coach'
                    && $currentId === $organizationId
                    && (int) $organization->id === $organizationId,
                    403
                );

                app(AcademyFinancialModuleBoundary::class)
                    ->assertLocked(
                        $organizationId,
                        ['teaching']
                    );

                $session = AcademyClassSession::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($sessionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $session->status === 'scheduled',
                    409
                );

                $profile = AcademyCoachProfile::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($session->coach_profile_id)
                    ->where('user_id', $fresh->id)
                    ->where('is_active', true)
                    ->first();

                abort_unless($profile, 403);

                $now = CarbonImmutable::now('UTC');

                $start = CarbonImmutable::parse(
                    $session->starts_at_utc,
                    'UTC'
                );

                $end = CarbonImmutable::parse(
                    $session->ends_at_utc,
                    'UTC'
                );

                abort_if(
                    $now->lessThan($start),
                    409,
                    'Class has not started.'
                );

                $record = AcademyTeachingRecord::query()
                    ->where('organization_id', $organizationId)
                    ->where('class_session_id', $sessionId)
                    ->lockForUpdate()
                    ->first();

                $reason = trim($reason ?? '');

                $correction = $now->greaterThanOrEqualTo($end)
                    || $record !== null;

                if ($record !== null) {
                    abort_unless(
                        $record->status === 'rejected',
                        409,
                        'Teaching record already submitted.'
                    );
                }

                abort_if(
                    $correction && $reason === '',
                    422,
                    'A correction reason is required.'
                );

                $record ??= new AcademyTeachingRecord;

                $record->forceFill([
                    'organization_id' => $organizationId,
                    'class_session_id' => $sessionId,
                    'submitted_by' => $fresh->id,
                    'checked_in_at_utc' => $now->format('Y-m-d H:i:s'),
                    'is_correction' => $correction,
                    'correction_reason' => $reason === '' ? null : $reason,
                    'status' => 'pending',
                    'reviewed_by' => null,
                    'reviewed_at_utc' => null,
                    'review_reason' => null,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'teaching_attendance',
                    action: 'submitted',
                    actor: $fresh,
                    subject: $record,
                    newValues: [
                        'session_id' => $sessionId,
                        'status' => 'pending',
                        'is_correction' => $correction,
                        'reason' => $record->correction_reason,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function review(
        Request $request,
        int $sessionId,
        int $submittedOrganization,
        string $decision,
        ?string $reason
    ): void {
        [$actor, $organizationId] =
            $this->authorization->owner(
                $request,
                $submittedOrganization
            );

        abort_unless(
            in_array($decision, ['approved', 'rejected'], true),
            422
        );

        $reason = trim($reason ?? '');

        abort_if(
            $decision === 'rejected' && $reason === '',
            422,
            'A rejection reason is required.'
        );

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $fresh
            ) use (
                $request,
                $sessionId,
                $organizationId,
                $decision,
                $reason
            ) {
                $this->authorization->owner(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $organization->id === $organizationId,
                    403
                );

                app(AcademyFinancialModuleBoundary::class)
                    ->assertLocked(
                        $organizationId,
                        ['teaching']
                    );

                $session = AcademyClassSession::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($sessionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $session->status === 'scheduled',
                    409
                );

                $now = CarbonImmutable::now('UTC');

                $end = CarbonImmutable::parse(
                    $session->ends_at_utc,
                    'UTC'
                );

                abort_if(
                    $now->lessThan($end),
                    409,
                    'Class must finish before review.'
                );

                $record = AcademyTeachingRecord::query()
                    ->where('organization_id', $organizationId)
                    ->where('class_session_id', $sessionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $record->status === 'pending',
                    409
                );

                $oldStatus = $record->status;

                $record->forceFill([
                    'status' => $decision,
                    'reviewed_by' => $fresh->id,
                    'reviewed_at_utc' => $now->format('Y-m-d H:i:s'),
                    'review_reason' => $reason === '' ? null : $reason,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'teaching_attendance',
                    action: $decision,
                    actor: $fresh,
                    subject: $record,
                    oldValues: [
                        'status' => $oldStatus,
                    ],
                    newValues: [
                        'session_id' => $sessionId,
                        'status' => $decision,
                        'reason' => $record->review_reason,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );
            }
        );
    }

    public function overview(
        Request $request,
        ?string $month
    ): array {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        if (config('academy-modules.enforcement_enabled', false)) {
            app(AcademyModuleRuntime::class)->requireEnabled(
                (int) $organizationId,
                'teaching'
            );
        }

        $academy = Organization::query()
            ->whereKey($organizationId)
            ->where('is_active', true)
            ->firstOrFail();

        $month ??= CarbonImmutable::now(
            $academy->timezone
        )->format('Y-m');

        $localStart = CarbonImmutable::createFromFormat(
            '!Y-m',
            $month,
            $academy->timezone
        );

        $start = $localStart
            ->utc()
            ->format('Y-m-d H:i:s');

        $end = $localStart
            ->addMonth()
            ->utc()
            ->format('Y-m-d H:i:s');

        $query = DB::table(
            'academy_class_sessions as sessions'
        )->join(
            'academy_coach_profiles as profiles',
            function ($join) {
                $join->on(
                    'profiles.id',
                    '=',
                    'sessions.coach_profile_id'
                )->on(
                    'profiles.organization_id',
                    '=',
                    'sessions.organization_id'
                );
            }
        )->join(
            'users as coaches',
            'coaches.id',
            '=',
            'profiles.user_id'
        )->leftJoin(
            'academy_teaching_records as teaching',
            function ($join) {
                $join->on(
                    'teaching.class_session_id',
                    '=',
                    'sessions.id'
                )->on(
                    'teaching.organization_id',
                    '=',
                    'sessions.organization_id'
                );
            }
        )->where(
            'sessions.organization_id',
            $organizationId
        )->where(
            'sessions.starts_at_utc',
            '>=',
            $start
        )->where(
            'sessions.starts_at_utc',
            '<',
            $end
        );

        if ($role === 'coach') {
            $query->where(
                'profiles.user_id',
                $actor->id
            );
        }

        $payroll = collect();

        // Admin salary data is not queried.
        if (in_array($role, ['owner', 'coach'], true)) {
            $payroll = (clone $query)
                ->where('sessions.status', 'scheduled')
                ->where('teaching.status', 'approved')
                ->where(
                    'sessions.ends_at_utc',
                    '<=',
                    CarbonImmutable::now('UTC')
                        ->format('Y-m-d H:i:s')
                )
                ->select([
                    'profiles.user_id',
                    'coaches.name as coach_name',
                    'sessions.currency',
                ])->selectRaw(
                    'COUNT(*) as approved_classes'
                )->selectRaw(
                    'SUM(sessions.rate_snapshot_minor) as total_minor'
                )->groupBy(
                    'profiles.user_id',
                    'coaches.name',
                    'sessions.currency'
                )->get();
        }

        $rows = $query->select([
            'sessions.id',
            'sessions.title',
            'sessions.starts_at_utc',
            'sessions.ends_at_utc',
            'sessions.status as class_status',
            'coaches.name as coach_name',
            'teaching.status as teaching_status',
            'teaching.is_correction',
            'teaching.correction_reason',
            'teaching.review_reason',
        ]);

        if (in_array($role, ['owner', 'coach'], true)) {
            $rows->addSelect([
                'sessions.rate_snapshot_minor',
                'sessions.currency',
            ]);
        }

        return [
            'academy' => $academy,
            'role' => $role,
            'month' => $month,
            'payroll' => $payroll,
            'sessions' => $rows
                ->latest('sessions.starts_at_utc')
                ->paginate(30)
                ->withQueryString(),
        ];
    }
}
