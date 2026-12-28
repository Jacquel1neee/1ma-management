<?php

namespace App\Http\Controllers;

use App\Services\AcademyStudentAttendanceService;
use Illuminate\Http\Request;

class AcademyStudentAttendanceController extends Controller
{
    public function index(
        Request $request,
        AcademyStudentAttendanceService $service
    ) {
        $data = $request->validate([
            'month' => [
                'nullable', 'date_format:Y-m',
            ],
        ]);

        return response()
            ->view(
                'academy.attendance.index',
                $service->index(
                    $request,
                    $data['month'] ?? null
                )
            )
            ->header('Cache-Control', 'no-store, private');
    }

    public function roster(
        Request $request,
        AcademyStudentAttendanceService $service,
        int $session
    ) {
        $data = $request->validate([
            'search' => [
                'nullable', 'string', 'max:100',
            ],
        ]);

        return response()
            ->view(
                'academy.attendance.roster',
                $service->roster(
                    $request,
                    $session,
                    $data['search'] ?? null
                )
            )
            ->header('Cache-Control', 'no-store, private');
    }

    public function save(
        Request $request,
        AcademyStudentAttendanceService $service,
        int $session
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'student_ids' => [
                'required', 'array', 'min:1', 'max:100',
            ],
            'student_ids.*' => [
                'required', 'integer', 'min:1', 'distinct',
            ],
            'status' => [
                'required', 'in:present,absent,late,void',
            ],
            'reason' => [
                'nullable', 'string', 'max:500',
            ],
        ]);

        $service->saveBatch(
            $request,
            $session,
            (int) $data['organization_id'],
            $data['student_ids'],
            $data['status'],
            $data['reason'] ?? null
        );

        return back()->with(
            'status',
            'Attendance saved.'
        );
    }

    public function policy(
        Request $request,
        AcademyStudentAttendanceService $service
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'correction_days' => [
                'required', 'integer', 'min:1', 'max:90',
            ],
        ]);

        $service->savePolicy(
            $request,
            (int) $data['organization_id'],
            (int) $data['correction_days']
        );

        return back()->with(
            'status',
            'Attendance correction policy saved.'
        );
    }
}
