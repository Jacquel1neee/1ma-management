<?php

namespace App\Services;

use App\Models\AcademyCompetitionTeam;
use App\Models\AcademyCompetitionTeamMember;
use Illuminate\Support\Facades\DB;

class AcademyCompetitionTeamNotifications
{
    private function recipients(int $organizationId, string $role)
    {
        return DB::table('organization_memberships as m')
            ->join(
                'organization_user_roles as ur',
                'ur.membership_id',
                '=',
                'm.id'
            )
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $organizationId)
            ->where('m.is_active', true)
            ->where('u.is_active', true)
            ->where('u.must_change_password', false)
            ->where('r.name', $role)
            ->where('r.guard_name', 'web');
    }

    private function parents(int $organizationId, int $studentId)
    {
        return $this->recipients($organizationId, 'parent')
            ->join('guardians as g', 'g.user_id', '=', 'm.user_id')
            ->join(
                'guardian_student as gs',
                'gs.guardian_id',
                '=',
                'g.id'
            )
            ->join('students as s', 's.id', '=', 'gs.student_id')
            ->where('g.organization_id', $organizationId)
            ->where('gs.organization_id', $organizationId)
            ->where('s.organization_id', $organizationId)
            ->where('s.id', $studentId)
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->where('g.is_active', true)
            ->where('gs.portal_access_enabled', true)
            ->pluck('m.user_id')
            ->unique();
    }

    private function send(
        int $organizationId,
        int $userId,
        int $memberId,
        string $type,
        string $message
    ): void {
        $identity = [
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'event_key' => "competition-team:$memberId:$type",
        ];

        if (DB::table('academy_notifications')->where($identity)->exists()) {
            return;
        }

        DB::table('academy_notifications')->insert(
            $identity + [
                'module' => 'competitions',
                'event_type' => $type,
                'title' => 'Competition team update',
                'message' => $message,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function memberEvent(
        AcademyCompetitionTeam $team,
        AcademyCompetitionTeamMember $member,
        string $type
    ): void {
        abort_unless(
            DB::transactionLevel() > 0
            && config('competitions.teams_enabled', false)
            && (int) $member->organization_id
                === (int) $team->organization_id
            && (int) $member->team_id === (int) $team->id
            && (int) $member->division_id === (int) $team->division_id,
            409
        );

        $org = (int) $team->organization_id;

        $message = match ($type) {
            'team_invited' => 'A team competition invitation is available.',

            'team_confirmed' => 'A team competition invitation has been accepted.',

            'team_withdrawn' => 'A team competition invitation has been withdrawn.',

            'team_removed' => 'A team competition roster has been updated.',

            'team_locked' => 'Your competition team roster has been confirmed.',

            'team_result_recorded' => 'A team competition result is available.',

            default => null,
        };

        abort_unless($message !== null, 422);

        $recipients = match ($type) {
            'team_confirmed', 'team_withdrawn' => $this->recipients($org, 'owner')
                ->pluck('m.user_id')
                ->unique(),

            default => $this->parents(
                $org,
                (int) $member->student_id
            ),
        };

        foreach ($recipients as $userId) {
            $this->send(
                $org,
                (int) $userId,
                (int) $member->id,
                $type,
                $message
            );
        }
    }
}
