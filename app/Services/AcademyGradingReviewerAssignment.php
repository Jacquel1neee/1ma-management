<?php

namespace App\Services;

use App\Models\AcademyGradingApplication;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyGradingReviewerAssignment
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function assign(
        Request $request,
        int $organizationId,
        int $applicationId,
        ?int $coachProfileId
    ): AcademyGradingApplication {
        return $this->authorization->write(
            $request,
            $organizationId,
            ['owner'],
            function ($organization, $actor) use (
                $request,
                $applicationId,
                $coachProfileId
            ) {
                $organizationId = (int) $organization->id;

                $application = AcademyGradingApplication::query()
                    ->forOrganization($organizationId)
                    ->whereKey($applicationId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $application->status === 'pending',
                    409
                );

                $oldId = $application->assigned_coach_profile_id;

                abort_if(
                    ($oldId === null && $coachProfileId === null)
                    || ($oldId !== null
                        && (int) $oldId === $coachProfileId),
                    409
                );

                if ($coachProfileId !== null) {
                    abort_unless($coachProfileId > 0, 422);

                    $profile = DB::table('academy_coach_profiles')
                        ->where('organization_id', $organizationId)
                        ->where('id', $coachProfileId)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($profile, 404);

                    $coach = User::query()
                        ->whereKey($profile->user_id)
                        ->lockForUpdate()
                        ->first();

                    abort_unless(
                        $coach
                        && $coach->is_active
                        && ! $coach->must_change_password
                        && ! $coach->isDeveloper(),
                        422
                    );

                    $membership = DB::table(
                        'organization_memberships as m'
                    )->join(
                        'organization_user_roles as ur',
                        'ur.membership_id',
                        '=',
                        'm.id'
                    )->join(
                        'roles as r',
                        'r.id',
                        '=',
                        'ur.role_id'
                    )
                        ->where('m.organization_id', $organizationId)
                        ->where('m.user_id', $coach->id)
                        ->where('m.is_active', true)
                        ->where('r.name', 'coach')
                        ->where('r.guard_name', 'web')
                        ->select('m.id')
                        ->lockForUpdate()
                        ->first();

                    abort_unless($membership, 422);

                    abort_if(
                        (int) $application->submitted_by
                        === (int) $coach->id,
                        422
                    );
                }

                $application->forceFill([
                    'assigned_coach_profile_id' => $coachProfileId,
                    'reviewer_assigned_by' => $actor->id,
                    'reviewer_assigned_at' => now('UTC'),
                ])->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: $coachProfileId === null
                        ? 'reviewer_removed'
                        : 'reviewer_assigned',
                    actor: $actor,
                    subject: $application,
                    oldValues: [
                        'assigned_coach_profile_id' => $oldId,
                    ],
                    newValues: [
                        'assigned_coach_profile_id' => $coachProfileId,
                        'reviewer_assigned_by' => $actor->id,
                        'student_id' => $application->student_id,
                        'grading_event_id' => $application->grading_event_id,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return $application;
            }
        );
    }
}
