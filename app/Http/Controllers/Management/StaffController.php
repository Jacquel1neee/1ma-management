<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\StaffPolicy;
use App\Services\OrganizationContext;
use App\Services\OrganizationStaffDirectory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    public function index(
        Request $request,
        StaffPolicy $policy
    ) {
        abort_unless(
            $policy->viewAny($request->user()),
            403
        );

        $roles = [
            'developer',
            'owner',
            'admin',
            'coach',
        ];

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in($roles)],
            'status' => ['nullable', Rule::in([
                'active',
                'inactive',
            ])],
        ]);

        $search = trim($validated['search'] ?? '');
        $role = $validated['role'] ?? '';
        $status = $validated['status'] ?? '';

        if (config('organization.authorization_enabled', false)) {
            $membership = app(
                OrganizationContext::class
            )->resolve($request->user(), $request->session());

            abort_unless($membership, 403);

            $data = app(
                OrganizationStaffDirectory::class
            )->build(
                (int) $membership->organization_id,
                $search,
                $role,
                $status
            );

            return response()->view(
                'management.staff.organization-index',
                $data
            )->header('Cache-Control', 'no-store, private');
        }

        $base = User::query()->role($roles);

        $statistics = [
            'total' => (clone $base)->count(),

            'active' => (clone $base)
                ->where('is_active', true)
                ->count(),

            'inactive' => (clone $base)
                ->where('is_active', false)
                ->count(),

            'custom_access' => (clone $base)
                ->whereHas('rolePermissions')
                ->count(),
        ];

        $query = (clone $base)
            ->with([
                'roles',
            ])
            ->select([
                'id',
                'name',
                'email',
                'is_active',
                'last_login_at',
                'created_at',
            ]);

        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            });
        }

        if ($role !== '') {
            $query->role($role);
        }

        if ($status !== '') {
            $query->where(
                'is_active',
                $status === 'active'
            );
        }

        $staff = $query
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15)
            ->appends([
                'search' => $search,
                'role' => $role,
                'status' => $status,
            ]);

        return response()->view(
            'management.staff.index',
            compact(
                'staff',
                'statistics',
                'roles',
                'search',
                'role',
                'status'
            )
        )->header('Cache-Control', 'no-store, private');
    }
}
