<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActiveRoleAuthorization;
use App\Services\StaffRoleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StaffRoleController extends Controller
{
    public function update(
        Request $request,
        User $staff,
        StaffRoleService $service,
        ActiveRoleAuthorization $authorization
    ) {
        abort_unless(
            $authorization->isManagement($request->user()),
            403
        );

        Gate::authorize('staff-policy.update', $staff);

        $data = $request->validate([
            'role' => [
                'required',
                Rule::in(['admin', 'coach']),
            ],
            'operation' => [
                'required',
                Rule::in(['assign', 'remove']),
            ],
        ]);

        if (config('organization.authorization_enabled', false)) {
            app(\App\Services\OrganizationStaffFormContext::class)
                ->validate($request);

            $service = app(
                \App\Services\OrganizationStaffRoleService::class
            );
        }

        $service->change(
            $request->user(),
            $staff,
            $data['role'],
            $data['operation'] === 'assign',
            $request
        );

        return redirect()
            ->route('admin.staff.edit', $staff)
            ->with('staff_saved', true);
    }
}
