<?php

namespace App\Services;

use App\Models\AcademyGradingApplication;
use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyGradingResultService
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private AcademyGradingParticipantAccess $participants,
        private OrganizationAuthorization $permissions,
        private AuditLogService $audit
    ) {}

    public function record(
        Request $request,
        int $organizationId,
        int $applicationId,
        string $result,
        ?string $notes = null
    ): AcademyGradingApplication {
        return $this->authorization->recordResult(
            $request,
            $organizationId,
            function ($organization, $actor, $role) use (
                $request,
                $applicationId,
                $result,
                $notes
            ) {
                $organizationId = (int) $organization->id;

                abort_unless(
                    $this->permissions->allows(
                        $actor,
                        $request->session(),
                        'grading.record-results'
                    ),
                    403
                );

                $application = $this->application(
                    $organizationId,
                    $applicationId
                );

                if ($role === 'coach') {
                    $this->participants->requireAssignedReviewer(
                        $request,
                        $actor,
                        $application
                    );
                }

                abort_unless(
                    in_array(
                        $result,
                        ['passed', 'failed', 'absent'],
                        true
                    ),
                    422
                );

                $notes = trim($notes ?? '');

                abort_if(mb_strlen($notes) > 1000, 422);

                abort_unless(
                    $application->status === 'approved',
                    409
                );

                abort_unless(
                    $application->result === null
                    && $application->result_recorded_at === null
                    && $application->exam_attendance === null,
                    409,
                    'Examination result already recorded.'
                );

                $this->requireExaminationStarted(
                    $organizationId,
                    $application
                );

                $this->requireFinancialClearance($application);

                $this->requireMatchingStudent(
                    $organizationId,
                    $application
                );

                $this->requireMatchingRule(
                    $organizationId,
                    $application
                );

                $attendance = $result === 'absent'
                    ? 'absent'
                    : 'present';

                $application->forceFill([
                    'exam_attendance' => $attendance,
                    'result' => $result,
                    'result_recorded_by' => $actor->id,
                    'result_recorded_at' => now('UTC'),
                    'result_notes' => $notes === '' ? null : $notes,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: 'result_recorded',
                    actor: $actor,
                    subject: $application,
                    oldValues: [
                        'result' => null,
                        'exam_attendance' => null,
                    ],
                    newValues: [
                        'grading_event_id' => $application->grading_event_id,
                        'student_id' => $application->student_id,
                        'exam_attendance' => $attendance,
                        'result' => $result,
                        'result_recorded_by' => $actor->id,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                app(AcademyGradingFinance::class)->notify($application, 'result_recorded');

                return $application;
            }
        );
    }

    public function promote(
        Request $request,
        int $organizationId,
        int $applicationId
    ): Student {
        return $this->authorization->write(
            $request,
            $organizationId,
            ['owner'],
            function ($organization, $actor) use (
                $request,
                $applicationId
            ) {
                $organizationId = (int) $organization->id;

                abort_unless(
                    $this->permissions->allows(
                        $actor,
                        $request->session(),
                        'grading.manage'
                    ),
                    403
                );

                $application = $this->application(
                    $organizationId,
                    $applicationId
                );

                abort_unless(
                    $application->status === 'approved'
                    && $application->result === 'passed'
                    && $application->exam_attendance === 'present'
                    && $application->result_recorded_by !== null
                    && $application->result_recorded_at !== null,
                    409,
                    'A valid passing result is required.'
                );

                $this->requireExaminationStarted(
                    $organizationId,
                    $application
                );

                $this->requireFinancialClearance($application);

                $existing = DB::table('academy_belt_promotions')
                    ->where('organization_id', $organizationId)
                    ->where(
                        'grading_application_id',
                        $application->id
                    )
                    ->lockForUpdate()
                    ->first();

                abort_if(
                    $existing !== null,
                    409,
                    'Application already promoted.'
                );

                $student = $this->requireMatchingStudent(
                    $organizationId,
                    $application
                );

                $this->requireMatchingRule(
                    $organizationId,
                    $application
                );

                $from = $application->from_belt_rank;
                $to = $application->to_belt_rank;

                $fromDan = (int) $application->from_dan;
                $toDan = (int) $application->to_dan;

                $belts = array_keys(
                    config('academy.belts', [])
                );

                $fromPosition = array_search(
                    $from,
                    $belts,
                    true
                );

                $toPosition = array_search(
                    $to,
                    $belts,
                    true
                );

                abort_unless(
                    $fromPosition !== false
                    && $toPosition !== false,
                    422
                );

                abort_unless(
                    $toPosition > $fromPosition
                    || (
                        $from === 'black'
                        && $to === 'black'
                        && $toDan > $fromDan
                    ),
                    422,
                    'Invalid promotion direction.'
                );

                abort_unless(
                    $to === 'black'
                        ? ($toDan >= 1 && $toDan <= 10)
                        : $toDan === 0,
                    422
                );

                $now = now('UTC');

                $promotionId = DB::table(
                    'academy_belt_promotions'
                )->insertGetId([
                    'organization_id' => $organizationId,
                    'grading_application_id' => $application->id,
                    'student_id' => $student->id,
                    'from_belt_rank' => $from,
                    'from_dan' => $fromDan,
                    'to_belt_rank' => $to,
                    'to_dan' => $toDan,
                    'promoted_by' => $actor->id,
                    'promoted_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $student->forceFill([
                    'belt_rank' => $to,
                    'dan' => $to === 'black' ? $toDan : null,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: 'belt_promoted',
                    actor: $actor,
                    subject: $student,
                    oldValues: [
                        'from_belt_rank' => $from,
                        'from_dan' => $fromDan,
                    ],
                    newValues: [
                        'grading_application_id' => $application->id,
                        'promotion_id' => $promotionId,
                        'student_id' => $student->id,
                        'grading_event_id' => $application->grading_event_id,
                        'to_belt_rank' => $to,
                        'to_dan' => $toDan,
                        'promoted_by' => $actor->id,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                app(AcademyGradingFinance::class)->notify($application, 'belt_promoted');

                return $student;
            }
        );
    }

    private function application(
        int $organizationId,
        int $applicationId
    ): AcademyGradingApplication {
        return AcademyGradingApplication::query()
            ->forOrganization($organizationId)
            ->whereKey($applicationId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function requireExaminationStarted(
        int $organizationId,
        AcademyGradingApplication $application
    ): void {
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
            409
        );

        abort_unless(
            CarbonImmutable::now('UTC')->greaterThanOrEqualTo(
                CarbonImmutable::parse(
                    $event->starts_at_utc,
                    'UTC'
                )
            ),
            409,
            'Examination has not started.'
        );
    }

    private function requireFinancialClearance(AcademyGradingApplication $application): void
    {
        app(AcademyGradingFinance::class)->requireClearance($application);
    }

    private function requireMatchingStudent(
        int $organizationId,
        AcademyGradingApplication $application
    ): Student {
        $student = Student::query()
            ->forOrganization($organizationId)
            ->whereKey($application->student_id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            $student->status === 'active',
            422
        );

        abort_unless(
            $student->belt_rank === $application->from_belt_rank
            && (int) $student->dan === (int) $application->from_dan,
            409,
            'Student rank changed after application.'
        );

        return $student;
    }

    private function requireMatchingRule(
        int $organizationId,
        AcademyGradingApplication $application
    ): void {
        $rule = AcademyGradingRule::query()
            ->forOrganization($organizationId)
            ->where('grading_event_id', $application->grading_event_id)
            ->whereKey($application->grading_rule_id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            $rule->from_belt_rank === $application->from_belt_rank
            && $rule->to_belt_rank === $application->to_belt_rank
            && (int) $rule->from_dan === (int) $application->from_dan
            && (int) $rule->to_dan === (int) $application->to_dan
            && (int) $rule->fee_minor === (int) $application->fee_minor
            && $rule->currency === $application->currency,
            409,
            'Grading rule snapshot mismatch.'
        );
    }
}
