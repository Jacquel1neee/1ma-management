<?php

namespace App\Services;

use App\Models\AcademyGradingApplication;
use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AcademyGradingReviewService
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function review(
        Request $request,
        int $organizationId,
        int $applicationId,
        string $decision,
        ?string $reason = null
    ): AcademyGradingApplication {
        return $this->authorization->reviewApplication(
            $request,
            $organizationId,
            function ($organization, $actor, $role) use (
                $request,
                $applicationId,
                $decision,
                $reason
            ) {
                $organizationId = (int) $organization->id;

                $data = $this->validateDecision(
                    $decision,
                    $reason
                );

                $application = AcademyGradingApplication::query()
                    ->forOrganization($organizationId)
                    ->whereKey($applicationId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($role === 'coach') {
                    app(AcademyGradingParticipantAccess::class)
                        ->requireAssignedReviewer(
                            $request,
                            $actor,
                            $application
                        );
                }

                abort_unless(
                    $application->status === 'pending',
                    409,
                    'Application has already been reviewed.'
                );

                $event = AcademyGradingEvent::query()
                    ->forOrganization($organizationId)
                    ->whereKey($application->grading_event_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    in_array(
                        $event->status,
                        ['published', 'registration_closed'],
                        true
                    ),
                    409,
                    'Examination is not available for review.'
                );

                $now = CarbonImmutable::now('UTC');

                abort_unless(
                    $now->lessThan(
                        CarbonImmutable::parse(
                            $event->starts_at_utc,
                            'UTC'
                        )
                    ),
                    409,
                    'Examination has already started.'
                );

                $oldValues = [
                    'status' => $application->status,
                    'attendance_count' => $application->attendance_count,
                ];

                if ($data['decision'] === 'approved') {
                    $student = Student::query()
                        ->forOrganization($organizationId)
                        ->whereKey($application->student_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_unless(
                        $student->status === 'active',
                        422,
                        'Student must be active.'
                    );

                    abort_unless(
                        $student->belt_rank
                            === $application->from_belt_rank
                        && (int) $student->dan
                            === (int) $application->from_dan,
                        422,
                        'Student rank has changed.'
                    );

                    $rule = AcademyGradingRule::query()
                        ->forOrganization($organizationId)
                        ->where(
                            'grading_event_id',
                            $event->id
                        )
                        ->whereKey(
                            $application->grading_rule_id
                        )
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_unless(
                        $rule->from_belt_rank
                            === $application->from_belt_rank
                        && $rule->to_belt_rank
                            === $application->to_belt_rank
                        && (int) $rule->from_dan
                            === (int) $application->from_dan
                        && (int) $rule->to_dan
                            === (int) $application->to_dan
                        && (int) $rule->fee_minor
                            === (int) $application->fee_minor
                        && $rule->currency
                            === $application->currency,
                        409,
                        'Grading rule snapshot mismatch.'
                    );

                    if ((int) $rule->minimum_attendance > 0) {
                        abort_unless(
                            (int) $rule->attendance_lookback_days > 0,
                            422,
                            'Invalid attendance requirement.'
                        );

                        $submittedAt = CarbonImmutable::parse(
                            $application->getRawOriginal('created_at'),
                            config('app.timezone', 'UTC')
                        )->utc();

                        $count = DB::table(
                            'academy_student_attendance as attendance'
                        )->join(
                            'academy_class_sessions as sessions',
                            function ($join) {
                                $join->on(
                                    'sessions.id',
                                    '=',
                                    'attendance.class_session_id'
                                )->on(
                                    'sessions.organization_id',
                                    '=',
                                    'attendance.organization_id'
                                );
                            }
                        )->where(
                            'attendance.organization_id',
                            $organizationId
                        )->where(
                            'attendance.student_id',
                            $student->id
                        )->whereIn(
                            'attendance.status',
                            ['present', 'late']
                        )->where(
                            'sessions.status',
                            'scheduled'
                        )->where(
                            'sessions.starts_at_utc',
                            '>=',
                            $submittedAt->subDays(
                                (int) $rule->attendance_lookback_days
                            )->format('Y-m-d H:i:s')
                        )->where(
                            'sessions.ends_at_utc',
                            '<=',
                            $submittedAt->format('Y-m-d H:i:s')
                        )->distinct()
                            ->count('attendance.class_session_id');

                        abort_unless(
                            $count >= (int) $rule->minimum_attendance,
                            422,
                            'Attendance eligibility is no longer met.'
                        );
                    }
                }

                $application->forceFill([
                    'status' => $data['decision'],
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => now(),
                    'review_reason' => $data['reason'],
                ])->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: $data['decision'] === 'approved'
                        ? 'application_approved'
                        : 'application_rejected',
                    actor: $actor,
                    subject: $application,
                    oldValues: $oldValues,
                    newValues: [
                        'grading_event_id' => $application->grading_event_id,
                        'student_id' => $application->student_id,
                        'status' => $application->status,
                        'reviewed_by' => $actor->id,
                        'reviewed_at' => now()->toIso8601String(),
                        'review_reason' => $data['reason'],
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                $finance = app(AcademyGradingFinance::class);
                $finance->notify($application, 'application_'.$application->status);
                if ($application->status === 'approved') {
                    $finance->approved($request, $application);
                }

                return $application;
            }
        );
    }

    public function validateDecision(
        string $decision,
        ?string $reason
    ): array {
        $reason = trim($reason ?? '');

        $data = Validator::make([
            'decision' => $decision,
            'reason' => $reason,
        ], [
            'decision' => [
                'required',
                'in:approved,rejected',
            ],
            'reason' => [
                'nullable',
                'string',
                'max:500',
            ],
        ])->validate();

        if ($decision === 'rejected' && $reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A rejection reason is required.',
            ]);
        }

        return [
            'decision' => $data['decision'],
            'reason' => $reason === '' ? null : $reason,
        ];
    }
}
