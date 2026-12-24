<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\StaffManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StaffManagementController extends Controller
{
    public function edit(User $staff)
    {
        Gate::authorize('staff-policy.view', $staff);

        return response()
            ->view('management.staff.edit', [
                'staff' => $staff,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function update(
        Request $request,
        User $staff,
        StaffManagementService $service
    ) {
        Gate::authorize('staff-policy.update', $staff);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $service->updateName(
            $request->user(),
            $staff,
            $data['name'],
            $request
        );

        return redirect()
            ->route('admin.staff.edit', $staff)
            ->with('staff_saved', true);
    }

    public function status(
        Request $request,
        User $staff,
        StaffManagementService $service
    ) {
        $data = $request->validate([
            'active' => ['required', Rule::in(['0', '1'])],
            'reason' => [
                'required_if:active,0',
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        $active = (string) $data['active'] === '1';

        Gate::authorize(
            'staff-policy.change-status',
            [$staff, $active]
        );

        $service->changeStatus(
            $request->user(),
            $staff,
            $active,
            $data['reason'] ?? null,
            $request
        );

        return redirect()
            ->route('admin.staff.edit', $staff)
            ->with('staff_saved', true);
    }
}
