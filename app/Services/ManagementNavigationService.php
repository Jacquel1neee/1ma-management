<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

class ManagementNavigationService
{
    public function items(Request $request, array $items): array
    {
        $role = $request->attributes->get('active_role');

        $enabled =
            config('organization.authorization_enabled', false)
            && $request->user()
            && ! $request->user()->isDeveloper()
            && in_array($role, ['owner', 'admin', 'coach'], true);

        $mapping = [
            'Coaches' => [
                'academy.coaching.index',
                ['academy.coaching.*', 'academy.operations.schedule'],
                ['owner', 'admin', 'coach'],
            ],
            'Attendance' => [
                'academy.attendance.index',
                ['academy.attendance.*', 'academy.operations.history'],
                ['owner', 'admin', 'coach'],
            ],
            'Teaching Records' => [
                'academy.teaching.index',
                ['academy.teaching.*'],
                ['owner', 'admin', 'coach'],
            ],
            'Payments' => ['academy.payments.index', ['academy.payments.*'], ['owner']],
            'Membership' => [
                'academy.memberships.index',
                ['academy.memberships.*'],
                ['owner'],
            ],
            'Payroll' => [
                'academy.operations.payroll',
                ['academy.operations.payroll'],
                ['owner', 'coach'],
            ],
            'Settings' => [
                'academy.settings.show',
                ['academy.settings.*', 'academy.ownership.*'],
                ['owner'],
            ],
        ];

        $result = [];

        foreach ($items as $item) {

            $visible = Gate::allows($item['permission']);
            $route = $item['route'];
            $patterns = [$route];
            $available = Route::has($route);

            if ($enabled && isset($mapping[$item['label']])) {

                [$route, $patterns, $roles] =
                    $mapping[$item['label']];

                $visible = in_array($role, $roles, true);
                $available = $visible && Route::has($route);

                if ($item['label'] === 'Membership') {
                    $available = $available
                        && Schema::hasTable(
                            'academy_membership_plans'
                        )
                        && Schema::hasTable(
                            'academy_invoices'
                        )
                        && Schema::hasColumn(
                            'academy_student_memberships',
                            'billing_anchor_on'
                        );
                }

                if ($item['label'] === 'Settings') {

                    $visible = $visible
                        || Gate::allows($item['permission']);

                    $available = $available
                        && app(AcademyOwnershipService::class)
                            ->canManageOwnership($request->user());
                }
            }

            if (! $visible) {
                continue;
            }

            $result[] = array_merge($item, [
                'route' => $route,
                'available' => $available,
                'active' => $available
                    && $request->routeIs(...$patterns),
            ]);
        }

        return $result;
    }
}
