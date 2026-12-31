<?php

namespace Tests\Feature\Authorization;

use App\Services\AcademyModuleRoutes;
use App\Services\AcademyModuleRuntime;
use App\Services\AcademyModuleVisibility;
use App\Services\OrganizationContext;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class AcademyModuleVisibilityTest extends TestCase
{
    private function visibility(): AcademyModuleVisibility
    {
        return app(AcademyModuleVisibility::class);
    }

    private function withModules(
        Request $request,
        array $modules
    ): AcademyModuleVisibility {
        config(['academy-modules.enforcement_enabled' => true]);

        $visibility = Mockery::mock(
            AcademyModuleVisibility::class,
            [
                app(AcademyModuleRuntime::class),
                app(AcademyModuleRoutes::class),
                app(OrganizationContext::class),
            ]
        )->makePartial();

        $visibility->shouldReceive('module')
            ->with($request, Mockery::type('string'))
            ->andReturnUsing(
                fn ($request, $module) => in_array(
                    $module,
                    $modules,
                    true
                )
            );

        return $visibility;
    }

    public function test_disabled_enforcement_preserves_navigation(): void
    {
        config(['academy-modules.enforcement_enabled' => false]);

        $items = [
            3 => [
                'route' => 'academy.grading.index',
                'permission' => 'grading.view',
                'available' => true,
            ],
            8 => [
                'route' => 'academy.payments.index',
                'permission' => 'payments.view',
                'available' => false,
            ],
        ];

        $this->assertSame(
            $items,
            $this->visibility()->filterNavigation(
                Request::create('/'),
                $items
            )
        );
    }

    public function test_disabled_enforcement_preserves_member_cards(): void
    {
        config(['academy-modules.enforcement_enabled' => false]);

        $items = [
            ['key' => 'member-grading'],
            ['key' => 'member-payments'],
        ];

        $this->assertSame(
            $items,
            $this->visibility()->filterMemberCards(
                Request::create('/'),
                $items
            )
        );
    }

    public function test_disabled_enforcement_preserves_mobile_navigation(): void
    {
        config(['academy-modules.enforcement_enabled' => false]);

        $items = [
            ['key' => 'home'],
            ['key' => 'attendance'],
            ['key' => 'account'],
        ];

        $this->assertSame(
            $items,
            $this->visibility()->filterMemberMobile(
                Request::create('/'),
                $items
            )
        );
    }

    public function test_missing_context_denies_module_visibility(): void
    {
        config(['academy-modules.enforcement_enabled' => true]);

        $request = Request::create('/');

        $this->assertFalse(
            $this->visibility()->module($request, 'grading')
        );

        $this->assertFalse(
            $this->visibility()->module($request, 'finance')
        );
    }

    public function test_missing_context_hides_mapped_routes(): void
    {
        config(['academy-modules.enforcement_enabled' => true]);

        $request = Request::create('/');

        $this->assertFalse(
            $this->visibility()->route(
                $request,
                'academy.grading.index'
            )
        );

        $this->assertFalse(
            $this->visibility()->route(
                $request,
                'academy.payments.index'
            )
        );

        $this->assertTrue(
            $this->visibility()->route(
                $request,
                'account.role.select'
            )
        );
    }

    public function test_permission_only_navigation_is_filtered(): void
    {
        config(['academy-modules.enforcement_enabled' => true]);

        $items = [
            [
                'route' => null,
                'permission' => 'grading.view',
            ],
            [
                'route' => null,
                'permission' => 'payments.view',
            ],
            [
                'route' => 'account.role.select',
                'permission' => null,
            ],
        ];

        $this->assertSame(
            [$items[2]],
            $this->visibility()->filterNavigation(
                Request::create('/'),
                $items
            )
        );
    }

    public function test_retained_navigation_is_not_modified(): void
    {
        config(['academy-modules.enforcement_enabled' => true]);

        $item = [
            'route' => 'account.role.select',
            'permission' => null,
            'available' => false,
            'active' => false,
            'label' => 'Account',
        ];

        $this->assertSame(
            [$item],
            $this->visibility()->filterNavigation(
                Request::create('/'),
                [$item]
            )
        );
    }

    public function test_member_cards_are_filtered_by_module(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules(
            $request,
            ['member_portal', 'grading']
        );

        $items = [
            ['key' => 'equipment-parent-entry'],
            ['key' => 'member-orders'],
            ['key' => 'member-grading'],
            ['key' => 'member-competitions'],
            ['key' => 'member-payments'],
        ];

        $this->assertSame(
            [$items[2]],
            $visibility->filterMemberCards($request, $items)
        );
    }

    public function test_equipment_cards_share_equipment_boundary(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules(
            $request,
            ['member_portal', 'equipment']
        );

        $items = [
            ['key' => 'equipment-parent-entry'],
            ['key' => 'member-orders'],
            ['key' => 'member-payments'],
        ];

        $this->assertSame(
            [$items[0], $items[1]],
            $visibility->filterMemberCards($request, $items)
        );
    }

    public function test_finance_card_does_not_require_grading(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules(
            $request,
            ['member_portal', 'finance']
        );

        $items = [
            ['key' => 'member-payments'],
            ['key' => 'member-grading'],
        ];

        $this->assertSame(
            [$items[0]],
            $visibility->filterMemberCards($request, $items)
        );
    }

    public function test_member_portal_disabled_hides_service_cards(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules(
            $request,
            ['grading', 'finance', 'equipment']
        );

        $this->assertSame(
            [],
            $visibility->filterMemberCards($request, [
                ['key' => 'member-grading'],
                ['key' => 'member-payments'],
            ])
        );
    }

    public function test_mobile_navigation_hides_disabled_modules(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules(
            $request,
            ['member_portal', 'students', 'attendance']
        );

        $items = [
            ['key' => 'home'],
            ['key' => 'services'],
            ['key' => 'profile'],
            ['key' => 'attendance'],
            ['key' => 'payments'],
            ['key' => 'store'],
            ['key' => 'progress'],
            ['key' => 'account'],
        ];

        $this->assertSame(
            [
                $items[0],
                $items[2],
                $items[3],
                $items[7],
            ],
            $visibility->filterMemberMobile(
                $request,
                $items
            )
        );
    }

    public function test_mobile_progress_can_use_competitions(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules(
            $request,
            ['member_portal', 'competitions']
        );

        $items = [
            ['key' => 'progress'],
            ['key' => 'payments'],
        ];

        $this->assertSame(
            [$items[0]],
            $visibility->filterMemberMobile($request, $items)
        );
    }

    public function test_mobile_services_requires_visible_cards(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules(
            $request,
            ['member_portal', 'grading']
        );

        $items = [
            ['key' => 'services'],
            ['key' => 'account'],
        ];

        $this->assertSame(
            $items,
            $visibility->filterMemberMobile(
                $request,
                $items,
                [['key' => 'member-grading']]
            )
        );

        $this->assertSame(
            [$items[1]],
            $visibility->filterMemberMobile(
                $request,
                $items,
                [['key' => 'member-payments']]
            )
        );
    }

    public function test_account_navigation_survives_portal_disable(): void
    {
        $request = Request::create('/');

        $visibility = $this->withModules($request, []);

        $items = [
            ['key' => 'home'],
            ['key' => 'account'],
        ];

        $this->assertSame(
            [$items[1]],
            $visibility->filterMemberMobile($request, $items)
        );
    }

    public function test_navigation_uses_resolved_tenant(): void
    {
        config(['academy-modules.enforcement_enabled' => true]);

        $runtime = Mockery::mock(AcademyModuleRuntime::class);

        $runtime->shouldReceive('modulesForPermission')
            ->with('grading.view')
            ->andReturn(['grading']);

        $runtime->shouldReceive('allowsPermission')
            ->with(101, 'grading.view')
            ->andReturnTrue();

        $routes = Mockery::mock(AcademyModuleRoutes::class);

        $routes->shouldReceive('modulesForRoute')
            ->with('academy.grading.index')
            ->andReturn(['grading']);

        $routes->shouldReceive('allows')
            ->with(101, 'academy.grading.index')
            ->andReturnTrue();

        $routes->shouldReceive('allows')
            ->with(202, 'academy.grading.index')
            ->andReturnFalse();

        $visibility = Mockery::mock(
            AcademyModuleVisibility::class,
            [
                $runtime,
                $routes,
                app(OrganizationContext::class),
            ]
        )->makePartial();

        $requestA = Request::create('/academy/a');
        $requestB = Request::create('/academy/b');

        $visibility->shouldReceive('organizationId')
            ->with($requestA)
            ->andReturn(101);

        $visibility->shouldReceive('organizationId')
            ->with($requestB)
            ->andReturn(202);

        $items = [
            [
                'route' => 'academy.grading.index',
                'permission' => 'grading.view',
            ],
        ];

        $this->assertSame(
            $items,
            $visibility->filterNavigation($requestA, $items)
        );

        $this->assertSame(
            [],
            $visibility->filterNavigation($requestB, $items)
        );
    }

    public function test_visibility_never_grants_missing_navigation(): void
    {
        config(['academy-modules.enforcement_enabled' => true]);

        $this->assertSame(
            [],
            $this->visibility()->filterNavigation(
                Request::create('/'),
                []
            )
        );
    }

    public function test_invalid_context_cannot_read_dashboard_modules(): void
    {
        config([
            'academy-modules.enforcement_enabled' => true,
            'organization.authorization_enabled' => false,
        ]);

        $request = Request::create('/dashboard');

        $request->attributes->set('organization_id', 101);

        $this->assertNull(
            $this->visibility()->organizationId($request)
        );

        foreach ([
            'students',
            'attendance',
            'membership',
            'finance',
            'payroll',
        ] as $module) {
            $this->assertFalse(
                $this->visibility()->module($request, $module)
            );
        }
    }
}
