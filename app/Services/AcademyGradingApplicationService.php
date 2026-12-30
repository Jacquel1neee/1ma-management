<?php

namespace App\Services;

use App\Models\AcademyGradingApplication;
use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcademyGradingApplicationService
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function submitByOwner(
        Request $request,
        int $organizationId,
        int $eventId,
        int $ruleId,
        int $studentId
    ): AcademyGradingApplication {
        return $this->authorization->write(
            $request,
            $organizationId,
            ['owner'],
            fn ($organization, $actor) => $this->persistApplication(
                $request,
                $organization,
                $actor,
                $eventId,
                $ruleId,
                $studentId,
                null
            )
        );
    }

    public function submitByParent(
        Request $request,
        int $organizationId,
        int $eventId,
        int $ruleId,
        int $studentId
    ): AcademyGradingApplication {
        return app(AcademyGradingParticipantAccess::class)
            ->submitAsParent(
                $request,
                $organizationId,
                $studentId,
                fn ($organization, $actor, $guardianId) => $this->persistApplication(
                    $request,
                    $organization,
                    $actor,
                    $eventId,
                    $ruleId,
                    $studentId,
                    $guardianId
                )
            );
    }

    private function persistApplication(
        Request $request,
        Organization $organization,
        User $actor,
        int $eventId,
        int $ruleId,
        int $studentId,
        ?int $guardianId
    ): AcademyGradingApplication {
        $organizationId = (int) $organization->id;

        $event = AcademyGradingEvent::query()
            ->forOrganization($organizationId)
            ->whereKey($eventId)
            ->lockForUpdate()
            ->firstOrFail();

        $now = CarbonImmutable::now('UTC');

        abort_unless(
            $event->status === 'published',
            409,
            'Registration is not open.'
        );

        abort_unless(
            $now->lessThan(
                CarbonImmutable::parse(
                    $event->registration_closes_at_utc,
                    'UTC'
                )
            ),
            409,
            'Registration deadline has passed.'
        );

        abort_unless(
            $now->lessThan(
                CarbonImmutable::parse(
                    $event->starts_at_utc,
                    'UTC'
                )
            ),
            409,
            'The examination has already started.'
        );

        $rule = AcademyGradingRule::query()
            ->forOrganization($organizationId)
            ->where('grading_event_id', $event->id)
            ->whereKey($ruleId)
            ->lockForUpdate()
            ->firstOrFail();

        $student = Student::query()
            ->forOrganization($organizationId)
            ->whereKey($studentId)
            ->lockForUpdate()
            ->firstOrFail();

        $this->assertStudentEligible($student, $rule);

        $exists = AcademyGradingApplication::query()
            ->forOrganization($organizationId)
            ->where('grading_event_id', $event->id)
            ->where('student_id', $student->id)
            ->exists();

        abort_if(
            $exists,
            409,
            'Student already has an application.'
        );

        $attendanceCount = null;

        if ((int) $rule->minimum_attendance > 0) {
            abort_unless(
                (int) $rule->attendance_lookback_days > 0,
                422,
                'Invalid attendance requirement.'
            );

            $attendanceCount = $this->countAttendance(
                $organizationId,
                (int) $student->id,
                (int) $rule->attendance_lookback_days,
                $now
            );

            if (
                $attendanceCount
                < (int) $rule->minimum_attendance
            ) {
                throw ValidationException::withMessages([
                    'student_id' => 'Minimum attendance requirement is not met.',
                ]);
            }
        }

        $snapshot = [
            'grading_event_id' => $event->id,
            'grading_rule_id' => $rule->id,
            'student_id' => $student->id,
            'status' => 'pending',
            'from_belt_rank' => $rule->from_belt_rank,
            'from_dan' => (int) $rule->from_dan,
            'to_belt_rank' => $rule->to_belt_rank,
            'to_dan' => (int) $rule->to_dan,
            'attendance_count' => $attendanceCount,
            'fee_minor' => (int) $rule->fee_minor,
            'currency' => $rule->currency,
        ];

        $application = new AcademyGradingApplication;

        $application->forceFill(array_merge(
            $snapshot,
            [
                'organization_id' => $organizationId,
                'guardian_id' => $guardianId,
                'submitted_by' => $actor->id,
                'invoice_id' => null,
            ]
        ));

        $application->saveOrFail();

        $this->audit->record(
            module: 'grading',
            action: 'application_submitted',
            actor: $actor,
            subject: $application,
            oldValues: [],
            newValues: array_merge($snapshot, [
                'guardian_id' => $guardianId,
            ]),
            request: $request,
            organizationId: $organizationId
        );

        app(AcademyGradingFinance::class)->notify($application, 'application_submitted');

        return $application;
    }

    private function assertStudentEligible(
        Student $student,
        AcademyGradingRule $rule
    ): void {
        abort_unless(
            $student->status === 'active',
            422,
            'Student must be active.'
        );

        abort_unless(
            $student->belt_rank === $rule->from_belt_rank
            && (int) $student->dan === (int) $rule->from_dan,
            422,
            'Student rank does not match the grading rule.'
        );
    }

    private function countAttendance(
        int $organizationId,
        int $studentId,
        int $lookbackDays,
        CarbonImmutable $now
    ): int {
        return DB::table(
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
            $studentId
        )->whereIn(
            'attendance.status',
            ['present', 'late']
        )->where(
            'sessions.status',
            'scheduled'
        )->where(
            'sessions.starts_at_utc',
            '>=',
            $now->subDays($lookbackDays)
                ->format('Y-m-d H:i:s')
        )->where(
            'sessions.ends_at_utc',
            '<=',
            $now->format('Y-m-d H:i:s')
        )->distinct()
            ->count('attendance.class_session_id');
    }
}
