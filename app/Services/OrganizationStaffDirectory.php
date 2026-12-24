<?php

namespace App\Services;

use App\Models\User;

class OrganizationStaffDirectory
{
    public function __construct(
        private OrganizationStaffService $staff
    ) {}

    public function build(
        int $organizationId,
        string $search = '',
        string $role = '',
        string $status = ''
    ): array {
        abort_unless(
            $role === ''
            || in_array($role, config('active-role.staff_roles', []), true),
            422
        );

        $base = $this->staff->query($organizationId);

        $active = fn ($query) => $query
            ->where('is_active', true)
            ->whereHas('user', fn ($user) => $user->where('is_active', true)
            );

        $total = (clone $base)->count();

        $activeCount = $active(clone $base)->count();

        $statistics = [
            'total' => $total,
            'active' => $activeCount,
            'inactive' => $total - $activeCount,
            'custom_access' => (clone $base)
                ->whereHas(
                    'assignedRoles.customPermissions.permission',
                    fn ($query) => $query->where('guard_name', 'web')
                )
                ->count(),
        ];

        $query = clone $base;

        if ($search !== '') {
            $query->whereHas('user', function ($user) use ($search) {
                $user->where(function ($fields) use ($search) {
                    $fields->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            });
        }

        if ($role !== '') {
            $query->whereHas('assignedRoles.role', fn ($roles) => $roles->where('guard_name', 'web')
                ->where('name', $role)
            );
        }

        if ($status === 'active') {
            $active($query);
        }

        if ($status === 'inactive') {
            $query->where(function ($membership) {
                $membership->where('is_active', false)
                    ->orWhereHas('user', fn ($user) => $user->where('is_active', false)
                    );
            });
        }

        $memberships = $query
            ->with([
                'user:id,name,email,is_active,last_login_at',
                'assignedRoles.role',
            ])
            ->orderBy(
                User::query()
                    ->select('name')
                    ->whereColumn(
                        'users.id',
                        'organization_memberships.user_id'
                    )
            )
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString();

        $memberships->through(function ($membership) {
            $user = $membership->user;

            $roles = $membership->assignedRoles
                ->pluck('role')
                ->filter()
                ->where('guard_name', 'web')
                ->where('name', '!=', 'developer')
                ->whereIn(
                    'name',
                    array_keys(config('active-role.roles', []))
                )
                ->values();

            return (object) [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $roles,
                'is_active' => $user->is_active
                    && $membership->is_active,
                'is_protected' => $roles->pluck('name')
                    ->contains('owner')
                    || $membership->assignedRoles
                        ->pluck('role')
                        ->filter()
                        ->where('guard_name', 'web')
                        ->contains('name', 'developer'),
                'last_login_at' => null,
            ];
        });

        return [
            'staff' => $memberships,
            'statistics' => $statistics,
            'roles' => config('active-role.staff_roles', []),
            'search' => $search,
            'role' => $role,
            'status' => $status,
        ];
    }
}
