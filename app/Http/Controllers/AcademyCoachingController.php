<?php

namespace App\Http\Controllers;

use App\Services\AcademyCoachingService;
use Illuminate\Http\Request;

class AcademyCoachingController extends Controller
{
    public function index(
        Request $request,
        AcademyCoachingService $service
    ) {
        return response()
            ->view(
                'academy.coaching',
                $service->overview($request)
            )
            ->header('Cache-Control', 'no-store, private');
    }

    public function saveCoach(
        Request $request,
        AcademyCoachingService $service
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'user_id' => [
                'required', 'integer', 'min:1',
            ],
            'grade' => [
                'nullable', 'string', 'max:80',
            ],
            'rate' => [
                'required',
                'regex:/\A\d{1,5}(?:\.\d{1,2})?\z/',
            ],
            'is_active' => [
                'required', 'boolean',
            ],
        ]);

        $service->saveCoach($request, $data);

        return back()->with(
            'status',
            'Coach profile saved.'
        );
    }

    public function schedule(
        Request $request,
        AcademyCoachingService $service
    ) {
        $data = $request->validate([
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
        ]);

        $service->schedule($request, $data);

        return back()->with(
            'status',
            'Class scheduled.'
        );
    }

    public function cancel(
        Request $request,
        AcademyCoachingService $service,
        int $session
    ) {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
        ]);

        $service->cancel(
            $request,
            $session,
            (int) $data['organization_id'],
            $data['reason'] ?? null
        );

        return back()->with(
            'status',
            'Class cancelled.'
        );
    }
}
