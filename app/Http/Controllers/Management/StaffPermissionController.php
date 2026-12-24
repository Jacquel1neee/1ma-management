<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\StaffPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;

class StaffPermissionController extends Controller
{
    public function index(Request $request, User $staff)
    {
        Gate::authorize(
            'staff-policy.view-permissions',
            $staff
        );

        $roles = $staff->roles()
            ->where('guard_name', 'web')
            ->whereIn('name', config('active-role.staff_roles'))
            ->orderBy('name')
            ->get();

        $role = $roles->firstWhere(
            'name',
            $request->query('role', $roles->first()?->name)
        );

        abort_unless($role, 404);

        $defaults = $role->permissions()
            ->pluck('name')
            ->all();

        $custom = $staff->rolePermissions()
            ->where('role_id', $role->id)
            ->with('permission')
            ->get()
            ->pluck('permission.name')
            ->all();

        $permissions = Permission::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get()
            ->groupBy(
                fn ($permission) => explode('.', $permission->name)[0]
            );

        return response()
            ->view('management.staff.permissions', compact(
                'staff',
                'roles',
                'role',
                'defaults',
                'custom',
                'permissions'
            ))
            ->header('Cache-Control', 'no-store, private');
    }

    public function update(
        Request $request,
        User $staff,
        StaffPermissionService $service
    ) {
        Gate::authorize(
            'staff-policy.view-permissions',
            $staff
        );

        $data = $request->validate([
            'role' => [
                'required',
                'string',
                Rule::in(config('active-role.staff_roles')),
            ],
            'permission' => [
                'required',
                'string',
                'max:150',
                Rule::exists('permissions', 'name')
                    ->where('guard_name', 'web'),
            ],
            'operation' => [
                'required',
                Rule::in(['grant', 'revoke']),
            ],
        ]);

        $service->change(
            $request->user(),
            $staff,
            $data['role'],
            $data['permission'],
            $data['operation'] === 'grant',
            $request
        );

        return redirect()->route(
            'admin.staff.permissions',
            [
                'staff' => $staff,
                'role' => $data['role'],
            ]
        )->with('permission_saved', true);
    }
}
