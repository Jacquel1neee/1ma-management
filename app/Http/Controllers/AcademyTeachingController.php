<?php

namespace App\Http\Controllers;

use App\Services\AcademyTeachingService;
use Illuminate\Http\Request;

class AcademyTeachingController extends Controller
{
    public function index(
        Request $request,
        AcademyTeachingService $service
    ) {
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        return response()
            ->view(
                'academy.teaching',
                $service->overview(
                    $request,
                    $data['month'] ?? null
                )
            )
            ->header('Cache-Control', 'no-store, private');
    }

    public function submit(
        Request $request,
        AcademyTeachingService $service,
        int $session
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'reason' => [
                'nullable', 'string', 'max:500',
            ],
        ]);

        $service->submit(
            $request,
            $session,
            (int) $data['organization_id'],
            $data['reason'] ?? null
        );

        return back()->with(
            'status',
            'Teaching record submitted for Owner approval.'
        );
    }

    public function review(
        Request $request,
        AcademyTeachingService $service,
        int $session
    ) {
        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'decision' => [
                'required', 'in:approved,rejected',
            ],
            'reason' => [
                'nullable', 'string', 'max:500',
            ],
        ]);

        $service->review(
            $request,
            $session,
            (int) $data['organization_id'],
            $data['decision'],
            $data['reason'] ?? null
        );

        return back()->with(
            'status',
            'Teaching record reviewed.'
        );
    }
}
