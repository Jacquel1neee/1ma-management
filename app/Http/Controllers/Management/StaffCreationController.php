<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Services\StaffCreationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class StaffCreationController extends Controller
{
    private function allowedRoles(): array
    {
        return array_values(array_filter(
            ['coach', 'admin'],
            fn ($role) => Gate::allows(
                'staff-policy.create',
                $role
            )
        ));
    }

    public function create()
    {
        $roles = $this->allowedRoles();

        abort_if(empty($roles), 403);

        return response()
            ->view('management.staff.create', [
                'roles' => $roles,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(
        Request $request,
        StaffCreationService $service
    ) {
        abort_if(empty($this->allowedRoles()), 403);

        if (config('organization.authorization_enabled', false)) {
            app(\App\Services\OrganizationStaffFormContext::class)
                ->validate($request);

            $service = app(
                \App\Services\OrganizationStaffCreationService::class
            );
        }

        $result = $service->create(
            $request->user(),
            $request->only(['name', 'email', 'role']),
            $request
        );

        return response()
            ->view('management.staff.created', [
                'staff' => $result['user'],
                'createdRole' => $request->input('role'),
                'temporaryPassword' => $result['temporary_password'],
            ], 201)
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
