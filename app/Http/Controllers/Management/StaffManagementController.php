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

        if (config('organization.authorization_enabled', false)) {
            $organizationId = app(
                \App\Services\OrganizationStaffAuthorization::class
            )->organizationId(request()->user());

            abort_if($organizationId === null, 403);

            $directory = app(
                \App\Services\OrganizationStaffService::class
            );

            $membership = $directory->membership(
                $organizationId,
                $staff
            );

            abort_unless($membership, 404);

            $roles = $directory->roles(
                $organizationId,
                $staff
            );

            return response()
                ->view('management.staff.organization-edit', [
                    'staff' => $staff,
                    'membership' => $membership,
                    'roles' => $roles,
                    'organizationId' => $organizationId,
                ])
                ->header('Cache-Control', 'no-store, private');
        }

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
        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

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

        if (config('organization.authorization_enabled', false)) {
            app(\App\Services\OrganizationStaffFormContext::class)
                ->validate($request);

            app(\App\Services\OrganizationStaffStatusService::class)
                ->change(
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
