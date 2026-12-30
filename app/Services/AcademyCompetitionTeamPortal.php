<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyCompetitionTeamPortal
{
    private function parentUser(
        Request $request,
        int $organizationId
    ): User {
        abort_unless(
            config('competitions.teams_enabled', false)
            && config('competitions.registration_enabled', false),
            404
        );

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->exists(
                config('platform.session_key')
            )
            && $request->attributes->get('organization_id')
                === $organizationId
            && $request->attributes->get('active_role') === 'parent',
            403
        );

        $actor = User::query()
            ->whereKey($request->user()->getKey())
            ->first();

        $permissions = app(OrganizationAuthorization::class);

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->must_change_password
            && ! $actor->isDeveloper()
            && (int) app(OrganizationContext::class)
                ->resolve($actor, $request->session())
                ?->organization_id === $organizationId
            && $permissions->role(
                $actor,
                $request->session()
            ) === 'parent'
            && $permissions->allows(
                $actor,
                $request->session(),
                'competitions.view'
            ),
            403
        );

        return $actor;
    }

    private function linkedMembers(
        int $organizationId,
        int $userId
    ) {
        return DB::table('academy_competition_team_members as tm')
            ->join(
                'academy_competition_teams as t',
                't.id',
                '=',
                'tm.team_id'
            )
            ->join(
                'academy_competition_divisions as d',
                'd.id',
                '=',
                'tm.division_id'
            )
            ->join(
                'academy_competitions as c',
                'c.id',
                '=',
                't.competition_id'
            )
            ->join('students as s', 's.id', '=', 'tm.student_id')
            ->where('tm.organization_id', $organizationId)
            ->where('t.organization_id', $organizationId)
            ->where('d.organization_id', $organizationId)
            ->where('c.organization_id', $organizationId)
            ->where('s.organization_id', $organizationId)
            ->whereColumn('t.division_id', 'tm.division_id')
            ->whereColumn('d.competition_id', 't.competition_id')
            ->where('s.status', 'active')
            ->whereNull('s.deleted_at')
            ->whereExists(function ($query) use (
                $organizationId,
                $userId
            ) {
                $query->selectRaw('1')
                    ->from('guardians as g')
                    ->join(
                        'guardian_student as gs',
                        'gs.guardian_id',
                        '=',
                        'g.id'
                    )
                    ->where('g.organization_id', $organizationId)
                    ->where('gs.organization_id', $organizationId)
                    ->where('g.user_id', $userId)
                    ->where('g.is_active', true)
                    ->where('gs.portal_access_enabled', true)
                    ->whereColumn('gs.student_id', 'tm.student_id');
            });
    }

    public function teams(
        Request $request,
        int $organizationId
    ) {
        $actor = $this->parentUser(
            $request,
            $organizationId
        );

        return $this->linkedMembers(
            $organizationId,
            (int) $actor->id
        )
            ->orderByDesc('tm.id')
            ->paginate(20, [
                'tm.id',
                'tm.student_id',
                'tm.team_id',
                'tm.status as invitation_status',
                't.name as team_name',
                't.status as team_status',
                's.name as student_name',
                'd.discipline',
                'd.name as division_name',
                'c.title as competition_title',
                'c.venue',
                'c.starts_at_utc',
                'c.registration_closes_at_utc',
                'c.timezone',
            ], 'teams');
    }

    private function notices(
        Request $request,
        int $organizationId,
        ?int $studentId = null
    ) {
        $actor = $this->parentUser(
            $request,
            $organizationId
        );

        $linked = $this->linkedMembers(
            $organizationId,
            (int) $actor->id
        );

        if ($studentId !== null) {
            $linked->where('tm.student_id', $studentId);
        }

        $key = DB::getDriverName() === 'mysql'
            ? "concat('competition-team:',tm.id,':',n.event_type)"
            : "'competition-team:' || tm.id || ':' || n.event_type";

        return DB::table('academy_notifications as n')
            ->where('n.organization_id', $organizationId)
            ->where('n.user_id', $actor->id)
            ->where('n.module', 'competitions')
            ->whereIn('n.event_type', [
                'team_invited',
                'team_locked',
                'team_result_recorded',
            ])
            ->whereExists(
                $linked->selectRaw('1')
                    ->whereRaw("n.event_key = $key")
                    ->where(function ($query) {
                        $query->where(function ($invited) {
                            $invited->where('n.event_type', 'team_invited')
                                ->where('tm.status', 'invited')
                                ->where('t.status', 'draft');
                        })->orWhere(function ($locked) {
                            $locked->where('n.event_type', 'team_locked')
                                ->where('tm.status', 'confirmed')
                                ->where('t.status', 'locked');
                        })->orWhere(function ($result) {
                            $result->where('n.event_type', 'team_result_recorded')
                                ->where('tm.status', 'confirmed')
                                ->where('t.status', 'locked')
                                ->whereExists(function ($record) {
                                    $record->selectRaw('1')
                                        ->from('academy_competition_team_result_members as rm')
                                        ->whereColumn('rm.organization_id', 'tm.organization_id')
                                        ->whereColumn('rm.team_member_id', 'tm.id')
                                        ->whereColumn('rm.team_id', 'tm.team_id')
                                        ->whereColumn('rm.student_id', 'tm.student_id');
                                });
                        });
                    })
            );
    }

    public function unreadForMemberStudent(
        Request $request,
        int $organizationId,
        int $studentId
    ): int {
        abort_unless($studentId > 0, 404);

        $query = $this->notices(
            $request,
            $organizationId,
            $studentId
        );

        if (! config('competitions.results_enabled', false)) {
            $query->where(
                'n.event_type',
                '!=',
                'team_result_recorded'
            );
        }

        return $query->whereNull('n.read_at')->count();
    }

    public function inbox(
        Request $request,
        int $organizationId
    ): array {
        $query = $this->notices($request, $organizationId);

        return [
            'unread' => (clone $query)
                ->whereNull('n.read_at')
                ->count(),

            'notifications' => $query
                ->orderByDesc('n.id')
                ->paginate(20, [
                    'n.id',
                    'n.event_type',
                    'n.title',
                    'n.message',
                    'n.created_at',
                    'n.read_at',
                ], 'team_notifications'),
        ];
    }

    public function markRead(
        Request $request,
        int $organizationId,
        int $notificationId
    ): void {
        DB::transaction(function () use (
            $request,
            $organizationId,
            $notificationId
        ) {
            $row = $this->notices($request, $organizationId)
                ->where('n.id', $notificationId)
                ->lockForUpdate()
                ->first(['n.id', 'n.user_id']);

            abort_unless($row, 404);

            DB::table('academy_notifications')
                ->where('organization_id', $organizationId)
                ->where('user_id', $row->user_id)
                ->where('id', $notificationId)
                ->whereNull('read_at')
                ->update([
                    'read_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }

    public function respond(
        Request $request,
        int $organizationId,
        int $teamId,
        int $studentId,
        bool $accept
    ): void {
        $this->parentUser($request, $organizationId);

        app(AcademyCompetitionTeamService::class)->respond(
            $request,
            $organizationId,
            $teamId,
            $studentId,
            $accept
        );
    }
}
