<?php

namespace App\Http\Controllers;

use App\Services\AcademyCoachingService;
use App\Services\AcademyPayrollSettlementService;
use App\Services\AcademyScheduleOperationsService;
use App\Services\AcademyStudentAttendanceService;
use Illuminate\Http\Request;

class AcademyOperationsController extends Controller
{
    private function scheduleRules(): array
    {
        return [
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'coach_profile_id' => [
                'required', 'integer', 'min:1',
            ],
            'title' => [
                'required', 'string', 'max:120',
            ],
            'starts_at' => [
                'required', 'date_format:Y-m-d\TH:i',
            ],
            'ends_at' => [
                'required', 'date_format:Y-m-d\TH:i',
            ],
        ];
    }

    public function schedule(
        Request $request,
        AcademyScheduleOperationsService $service
    ) {
        return response()
            ->view(
                'academy.operations.schedule',
                $service->overview($request)
            )
            ->header('Cache-Control', 'no-store, private');
    }

    public function repeat(
        Request $request,
        AcademyScheduleOperationsService $service
    ) {
        $data = $request->validate(
            array_merge(
                $this->scheduleRules(),
                [
                    'weeks' => [
                        'required', 'integer', 'min:1', 'max:12',
                    ],
                ]
            )
        );

        $service->repeat($request, $data);

        return back()->with(
            'status',
            'Weekly classes created.'
        );
    }

    public function closeDate(
        Request $request,
        AcademyScheduleOperationsService $service
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'date' => [
                'required', 'date_format:Y-m-d',
            ],
            'reason' => [
                'required', 'string', 'max:200',
            ],
            'keep_session_ids' => [
                'sometimes', 'array', 'max:100',
            ],
            'keep_session_ids.*' => [
                'required', 'integer', 'min:1', 'distinct',
            ],
        ]);

        $service->closeDate(
            $request,
            (int) $data['organization_id'],
            $data['date'],
            $data['reason'],
            $data['keep_session_ids'] ?? []
        );

        return back()->with(
            'status',
            'Academy closure saved.'
        );
    }

    public function exception(
        Request $request,
        AcademyCoachingService $service
    ) {
        $data = $request->validate(
            array_merge(
                $this->scheduleRules(),
                [
                    'exception_reason' => [
                        'required', 'string', 'max:200',
                    ],
                ]
            )
        );

        $service->schedule(
            $request,
            $data,
            $data['exception_reason']
        );

        return back()->with(
            'status',
            'Holiday exception class created. The date remains closed.'
        );
    }

    public function reopen(
        Request $request,
        AcademyScheduleOperationsService $service,
        int $closure
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
        ]);

        $service->reopen(
            $request,
            (int) $data['organization_id'],
            $closure
        );

        return back()->with(
            'status',
            'Date reopened. Cancelled classes remain cancelled.'
        );
    }

    public function reschedule(
        Request $request,
        AcademyScheduleOperationsService $service
    ) {
        $data = $request->validate(
            array_merge(
                $this->scheduleRules(),
                [
                    'session_id' => [
                        'required', 'integer', 'min:1',
                    ],
                    'reason' => [
                        'required', 'string', 'max:200',
                    ],
                ]
            )
        );

        $service->reschedule(
            $request,
            (int) $data['session_id'],
            $data
        );

        return back()->with(
            'status',
            'Replacement class created.'
        );
    }

    public function payroll(
        Request $request,
        AcademyPayrollSettlementService $service
    ) {
        $data = $request->validate([
            'month' => [
                'nullable', 'date_format:Y-m',
            ],
        ]);

        return response()
            ->view(
                'academy.operations.payroll',
                $service->overview(
                    $request,
                    $data['month'] ?? null
                )
            )
            ->header('Cache-Control', 'no-store, private');
    }

    public function settle(
        Request $request,
        AcademyPayrollSettlementService $service
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'coach_profile_id' => [
                'required', 'integer', 'min:1',
            ],
            'month' => [
                'required', 'date_format:Y-m',
            ],
            'currency' => [
                'required', 'regex:/\A[A-Z]{3}\z/',
            ],
            'paid_on' => [
                'required', 'date_format:Y-m-d',
            ],
            'payment_reference' => [
                'required', 'string', 'max:120',
            ],
        ]);

        $service->settle($request, $data);

        return back()->with(
            'status',
            'Salary payment recorded.'
        );
    }

    public function history(
        Request $request,
        AcademyStudentAttendanceService $service,
        int $student
    ) {
        return response()
            ->view(
                'academy.operations.history',
                $service->history($request, $student)
            )
            ->header('Cache-Control', 'no-store, private');
    }
}
