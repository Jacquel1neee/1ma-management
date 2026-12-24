<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActiveRoleAuthorization;
use App\Services\StaffPasswordService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class StaffPasswordController extends Controller
{
    public function reset(
        Request $request,
        User $staff,
        StaffPasswordService $service,
        ActiveRoleAuthorization $authorization
    ) {
        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

        abort_unless(
            $authorization->isManagement($request->user()),
            403
        );

        Gate::authorize('staff-policy.update', $staff);

        abort_unless($staff->is_active, 403);

        $data = $request->validate([
            'password' => [
                'required',
                'string',
                'max:72',
            ],
            'confirm_reset' => [
                'required',
                'accepted',
            ],
        ]);

        $temporaryPassword = $service->reset(
            $request->user(),
            $staff,
            $data['password'],
            $request
        );

        return response()
            ->view('management.staff.password-reset', [
                'staff' => $staff,
                'temporaryPassword' => $temporaryPassword,
            ])
            ->header(
                'Cache-Control',
                'no-store, private, max-age=0'
            )
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
