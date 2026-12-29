<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

class ManagementNavigationService
{
    private function originalItems(Request $request, array $items): array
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

    public function items(
        Request $request,
        array $items
    ): array {
        $resolved = $this->originalItems($request, $items);

        if (! config('organization.authorization_enabled')) {
            return $resolved;
        }

        $notificationHeader = app(
            AcademyNotificationInbox::class
        )->header($request);

        foreach ($resolved as &$item) {
            if (
                ($item['permission'] ?? null) === 'notifications.view'
                || ($item['route'] ?? null) === 'admin.notifications.index'
                || in_array(
                    $item['label'] ?? '',
                    ['Notifications', 'Alerts'],
                    true
                )
            ) {
                $item['route'] = 'academy.notifications.index';

                $item['available'] = $notificationHeader !== null
                    && Route::has(
                        'academy.notifications.index'
                    );

                $item['active'] = $item['available']
                    && $request->routeIs('academy.notifications.*');
            }

            if (($item['route'] ?? null) === 'academy.payments.index') {
                $item['available'] = $item['available']
                    && Schema::hasTable(
                        'academy_payment_receipt_events'
                    )
                    && Schema::hasTable(
                        'academy_payment_authorizations'
                    )
                    && Schema::hasTable(
                        'academy_notifications'
                    );

                $item['active'] = $item['available']
                    && $request->routeIs(
                        'academy.payments.*',
                        'academy.operations.outgoing.*'
                    );
            }

            if (
                ($item['route'] ?? null) === 'academy.operations.payroll'
                && $request->attributes->get('active_role') === 'coach'
            ) {
                $item['active'] = $item['available']
                    && $request->routeIs(
                        'academy.operations.payroll',
                        'academy.operations.outgoing.*'
                    );
            }
        }

        unset($item);

        return $resolved;
    }
}
