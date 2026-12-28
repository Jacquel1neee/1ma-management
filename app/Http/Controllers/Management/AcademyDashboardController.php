<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Services\AcademyCoachingAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AcademyDashboardController extends Controller
{
    public function __invoke(
        Request $request,
        AcademyCoachingAuthorization $authorization
    ) {
        $metrics = [
            'enabled' => false,
            'role' => null,
            'students' => null,
            'coaches' => null,
            'attendance' => null,
            'teaching' => null,
            'earnings' => null,
            'weekly' => [],
        ];

        $role = $request->attributes->get('active_role');

        if (
            config('organization.authorization_enabled', false)
            && $request->user()
            && ! $request->user()->isDeveloper()
            && in_array($role, ['owner', 'admin', 'coach'], true)
        ) {

            [$actor, $organizationId, $role] =
                $authorization->context($request);

            $academy = Organization::query()
                ->whereKey($organizationId)
                ->firstOrFail();

            $metrics['enabled'] = true;
            $metrics['role'] = $role;

            $today = CarbonImmutable::now($academy->timezone)
                ->startOfDay();

            $monthStart = $today->startOfMonth();
            $monthEnd = $monthStart->addMonth();

            if (Gate::allows('students.view')) {

                $metrics['students'] = Student::query()
                    ->where('organization_id', $organizationId)
                    ->where('status', 'active')
                    ->count();
            }

            if (
                in_array($role, ['owner', 'admin'], true)
                && Gate::allows('coaches.view')
            ) {

                $metrics['coaches'] =
                    OrganizationMembership::query()
                        ->where('organization_id', $organizationId)
                        ->where('is_active', true)
                        ->whereHas('user', fn ($query) => $query
                            ->where('is_active', true)
                            ->where('must_change_password', false)
                            ->whereDoesntHave(
                                'roles',
                                fn ($r) => $r
                                    ->where('name', 'developer')
                                    ->where('guard_name', 'web')
                            ))
                        ->whereHas('assignedRoles.role', fn ($query) => $query
                            ->where('name', 'coach')
                            ->where('guard_name', 'web'))
                        ->count();
            }

            if (Gate::allows('attendance.view')) {

                $attendance = DB::table(
                    'academy_student_attendance as attendance'
                )->join(
                    'academy_class_sessions as sessions',
                    function ($join) {
                        $join->on(
                            'attendance.class_session_id',
                            '=',
                            'sessions.id'
                        )->on(
                            'attendance.organization_id',
                            '=',
                            'sessions.organization_id'
                        );
                    }
                )->where(
                    'attendance.organization_id',
                    $organizationId
                )->whereIn(
                    'attendance.status',
                    ['present', 'late']
                )->where(
                    'sessions.status',
                    'scheduled'
                );

                if ($role === 'coach') {

                    $attendance->whereIn(
                        'sessions.coach_profile_id',
                        DB::table('academy_coach_profiles')
                            ->where('organization_id', $organizationId)
                            ->where('user_id', $actor->id)
                            ->select('id')
                    );
                }

                for ($offset = 6; $offset >= 0; $offset--) {

                    $day = $today->subDays($offset);

                    $count = (clone $attendance)
                        ->where(
                            'sessions.starts_at_utc',
                            '>=',
                            $day->utc()
                        )
                        ->where(
                            'sessions.starts_at_utc',
                            '<',
                            $day->addDay()->utc()
                        )
                        ->count();

                    $metrics['weekly'][] = [
                        'label' => $day->format('D'),
                        'count' => $count,
                    ];

                    if ($offset === 0) {
                        $metrics['attendance'] = $count;
                    }
                }
            }

            if ($role === 'coach') {

                $teaching =
                    DB::table('academy_teaching_records as records')
                        ->join(
                            'academy_class_sessions as sessions',
                            function ($join) {
                                $join->on(
                                    'records.class_session_id',
                                    '=',
                                    'sessions.id'
                                )->on(
                                    'records.organization_id',
                                    '=',
                                    'sessions.organization_id'
                                );
                            }
                        )
                        ->where(
                            'records.organization_id',
                            $organizationId
                        )
                        ->whereIn(
                            'sessions.coach_profile_id',
                            DB::table('academy_coach_profiles')
                                ->where('organization_id', $organizationId)
                                ->where('user_id', $actor->id)
                                ->select('id')
                        )
                        ->where('sessions.status', 'scheduled')
                        ->where(
                            'sessions.starts_at_utc',
                            '>=',
                            $monthStart->utc()
                        )
                        ->where(
                            'sessions.starts_at_utc',
                            '<',
                            $monthEnd->utc()
                        );

                if (Gate::allows('teaching.view-own')) {

                    $metrics['teaching'] = (clone $teaching)
                        ->whereIn('records.status', [
                            'pending', 'approved',
                        ])
                        ->count();
                }

                if (Gate::allows('payroll.view-own')) {

                    $earnings = (clone $teaching)
                        ->where('records.status', 'approved')
                        ->where('sessions.ends_at_utc', '<=', now()->utc())
                        ->selectRaw(
                            'sessions.currency, SUM(sessions.rate_snapshot_minor) AS total_minor'
                        )
                        ->groupBy('sessions.currency')
                        ->get();

                    $metrics['earnings'] = $earnings->isEmpty()
                        ? $academy->currency.' 0.00'
                        : $earnings->map(fn ($row) => $row->currency.' '.number_format(
                            $row->total_minor / 100,
                            2
                        )
                        )->implode(' / ');
                }
            }
        }

        return response()->view(
            'management.dashboard',
            ['dashboardMetrics' => $metrics]
        )->header('Cache-Control', 'no-store, private');
    }
}
