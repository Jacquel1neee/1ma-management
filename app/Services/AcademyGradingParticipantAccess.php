<?php

namespace App\Services;

use App\Models\AcademyGradingApplication;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AcademyGradingParticipantAccess
{
    public function __construct(
        private OrganizationAuthorization $authorization,
        private OrganizationStaffAuthorization $organizations,
        private OrganizationWriteTransaction $transactions,
        private AcademyGradingGuardianAccess $guardians
    ) {}

    private function parentContext(
        Request $request,
        int $organizationId
    ): User {
        $actor = $request->user();

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $actor instanceof User
            && $request->hasSession()
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->attributes->get('organization_id')
                === $organizationId
            && $request->attributes->get('active_role')
                === 'parent',
            403
        );

        $fresh = User::query()->find($actor->getKey());

        abort_unless(
            $fresh
            && $fresh->is_active
            && ! $fresh->must_change_password
            && ! $fresh->isDeveloper()
            && $this->organizations->organizationId($fresh)
                === $organizationId
            && $this->authorization->role(
                $fresh,
                $request->session()
            ) === 'parent'
            && $this->authorization->allows(
                $fresh,
                $request->session(),
                'grading.apply'
            ),
            403
        );

        return $fresh;
    }

    public function submitAsParent(
        Request $request,
        int $organizationId,
        int $studentId,
        Closure $operation
    ): mixed {
        $actor = $this->parentContext(
            $request,
            $organizationId
        );

        foreach ([
            'academy_grading_events',
            'academy_grading_rules',
            'academy_grading_applications',
            'academy_belt_promotions',
        ] as $table) {
            abort_unless(
                Schema::hasTable($table),
                503
            );
        }

        return $this->transactions->run(
            $actor,
            function ($organization, $freshActor) use (
                $request,
                $organizationId,
                $studentId,
                $operation
            ) {
                $current = $this->parentContext(
                    $request,
                    $organizationId
                );

                abort_unless(
                    (int) $organization->id === $organizationId
                    && $current->getKey()
                        === $freshActor->getKey(),
                    403
                );

                $this->guardians->requireLinkedStudent(
                    $freshActor,
                    $organizationId,
                    $studentId
                );

                $guardian = DB::table('guardians')
                    ->where('organization_id', $organizationId)
                    ->where('user_id', $freshActor->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                abort_unless($guardian, 403);

                return $operation(
                    $organization,
                    $freshActor,
                    (int) $guardian->id
                );
            }
        );
    }

    public function requireAssignedReviewer(
        Request $request,
        User $actor,
        AcademyGradingApplication $application
    ): void {
        $organizationId = (int) $application->organization_id;

        abort_unless(
            DB::transactionLevel() > 0
            && $request === app('request')
            && $request->hasSession()
            && $request->user()?->getKey() === $actor->getKey()
            && $request->attributes->get('organization_id')
                === $organizationId
            && $request->attributes->get('active_role')
                === 'coach'
            && $application->assigned_coach_profile_id !== null
            && $this->organizations->organizationId($actor)
                === $organizationId
            && $this->authorization->role(
                $actor,
                $request->session()
            ) === 'coach'
            && $this->authorization->allows(
                $actor,
                $request->session(),
                'grading.approve'
            ),
            403
        );

        $profile = DB::table('academy_coach_profiles')
            ->where('organization_id', $organizationId)
            ->where('id', $application->assigned_coach_profile_id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($profile, 403);

        abort_if(
            (int) $application->submitted_by === (int) $actor->id,
            403
        );

        $isGuardian = DB::table('guardians as g')
            ->join(
                'guardian_student as gs',
                function ($join) {
                    $join->on('gs.guardian_id', '=', 'g.id')
                        ->on(
                            'gs.organization_id',
                            '=',
                            'g.organization_id'
                        );
                }
            )
            ->where('g.organization_id', $organizationId)
            ->where('g.user_id', $actor->id)
            ->where('gs.student_id', $application->student_id)
            ->lockForUpdate()
            ->first();

        abort_if($isGuardian !== null, 403);

        $ownStudent = DB::table('students')
            ->where('organization_id', $organizationId)
            ->where('id', $application->student_id)
            ->where('user_id', $actor->id)
            ->lockForUpdate()
            ->first();

        abort_if($ownStudent !== null, 403);
    }
}
