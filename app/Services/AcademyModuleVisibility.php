<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

class AcademyModuleVisibility
{
    public function __construct(
        private AcademyModuleRuntime $runtime,
        private AcademyModuleRoutes $routes,
        private OrganizationContext $organizations
    ) {}

    public function organizationId(Request $request): ?int
    {
        $actor = $request->user();

        if (
            ! config('organization.authorization_enabled', false)
            || ! $actor instanceof User
            || ! $request->hasSession()
            || $request->session()->exists(config('platform.session_key'))
            || ! $actor->is_active
            || $actor->must_change_password
            || $actor->isDeveloper()
        ) {
            return null;
        }

        $actor = $actor->fresh();

        if (
            ! $actor
            || ! $actor->is_active
            || $actor->must_change_password
            || $actor->isDeveloper()
        ) {
            return null;
        }

        $membership = $this->organizations->resolve(
            $actor,
            $request->session()
        );

        if (
            ! $membership
            || ! $membership->is_active
            || (int) $membership->organization_id < 1
            || $request->attributes->get('organization_id')
                !== (int) $membership->organization_id
        ) {
            return null;
        }

        return (int) $membership->organization_id;
    }

    public function module(
        Request $request,
        string $module
    ): bool {
        if (! config('academy-modules.enforcement_enabled', false)) {
            return true;
        }

        $organizationId = $this->organizationId($request);

        return $organizationId !== null
            && $this->runtime->enabled($organizationId, $module);
    }

    public function route(
        Request $request,
        ?string $name
    ): bool {
        if (! config('academy-modules.enforcement_enabled', false)) {
            return true;
        }

        if ($this->routes->modulesForRoute($name) === []) {
            return true;
        }

        $organizationId = $this->organizationId($request);

        return $organizationId !== null
            && $this->routes->allows($organizationId, $name);
    }

    public function permission(
        Request $request,
        ?string $permission
    ): bool {
        if (
            ! config('academy-modules.enforcement_enabled', false)
            || $permission === null
            || $this->runtime->modulesForPermission($permission) === []
        ) {
            return true;
        }

        $organizationId = $this->organizationId($request);

        return $organizationId !== null
            && $this->runtime->allowsPermission(
                $organizationId,
                $permission
            );
    }

    public function filterNavigation(
        Request $request,
        array $items
    ): array {
        if (! config('academy-modules.enforcement_enabled', false)) {
            return $items;
        }

        return array_values(array_filter(
            $items,
            function (array $item) use ($request): bool {
                $route = $item['route'] ?? null;
                $permission = $item['permission'] ?? null;

                return $this->route(
                    $request,
                    is_string($route) ? $route : null
                ) && $this->permission(
                    $request,
                    is_string($permission) ? $permission : null
                );
            }
        ));
    }

    public function filterMemberCards(
        Request $request,
        array $items
    ): array {
        if (! config('academy-modules.enforcement_enabled', false)) {
            return $items;
        }

        $mapping = [
            'equipment-parent-entry' => 'equipment',
            'member-orders' => 'equipment',
            'member-grading' => 'grading',
            'member-competitions' => 'competitions',
            'member-payments' => 'finance',
        ];

        return array_values(array_filter(
            $items,
            function (array $item) use ($request, $mapping): bool {
                $module = $mapping[$item['key'] ?? ''] ?? null;

                return $module !== null
                    && $this->module($request, 'member_portal')
                    && $this->module($request, $module);
            }
        ));
    }

    public function filterMemberMobile(
        Request $request,
        array $items,
        array $cards = []
    ): array {
        if (! config('academy-modules.enforcement_enabled', false)) {
            return $items;
        }

        $mapping = [
            'profile' => 'students',
            'attendance' => 'attendance',
            'payments' => 'finance',
            'store' => 'equipment',
        ];

        return array_values(array_filter(
            $items,
            function (array $item) use (
                $request,
                $mapping,
                $cards
            ): bool {
                $key = $item['key'] ?? '';

                if ($key === 'account') {
                    return true;
                }

                if (! $this->module($request, 'member_portal')) {
                    return false;
                }

                if ($key === 'services') {
                    return $this->filterMemberCards(
                        $request,
                        $cards
                    ) !== [];
                }

                if ($key === 'progress') {
                    return $this->module($request, 'grading')
                        || $this->module($request, 'competitions');
                }

                $module = $mapping[$key] ?? null;

                return $module === null
                    || $this->module($request, $module);
            }
        ));
    }
}
