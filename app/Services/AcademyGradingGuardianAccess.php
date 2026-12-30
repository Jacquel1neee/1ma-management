<?php

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AcademyGradingGuardianAccess
{
    /**
     * Additional relationship check for an already authorized parent.
     * Must run inside the organization write transaction.
     */
    public function requireLinkedStudent(
        User $actor,
        int $organizationId,
        int $studentId
    ): Student {
        abort_unless(
            DB::transactionLevel() > 0
            && $organizationId > 0
            && $studentId > 0
            && $actor->exists
            && $actor->getKey() !== null,
            403
        );

        $organization = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($organization, 403);

        $freshActor = User::query()
            ->whereKey($actor->getKey())
            ->lockForUpdate()
            ->first();

        abort_unless(
            $freshActor
            && $freshActor->is_active
            && ! $freshActor->must_change_password,
            403
        );

        $membership = DB::table('organization_memberships')
            ->where('organization_id', $organizationId)
            ->where('user_id', $freshActor->getKey())
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($membership, 403);

        $parentRole = DB::table('organization_user_roles as our')
            ->join('roles as r', 'r.id', '=', 'our.role_id')
            ->where('our.membership_id', $membership->id)
            ->where('r.name', 'parent')
            ->where('r.guard_name', 'web')
            ->select('our.membership_id')
            ->lockForUpdate()
            ->first();

        abort_unless($parentRole, 403);

        $guardian = DB::table('guardians')
            ->where('organization_id', $organizationId)
            ->where('user_id', $freshActor->getKey())
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        abort_unless($guardian, 403);

        $relationship = DB::table('guardian_student')
            ->where('organization_id', $organizationId)
            ->where('guardian_id', $guardian->id)
            ->where('student_id', $studentId)
            ->where('portal_access_enabled', true)
            ->lockForUpdate()
            ->first();

        abort_unless($relationship, 403);

        $student = Student::query()
            ->where('organization_id', $organizationId)
            ->whereKey($studentId)
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        abort_unless($student, 403);

        return $student;
    }
}
