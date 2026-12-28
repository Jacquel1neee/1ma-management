@php
    $academyBranding = app(\App\Services\AcademyBrandingService::class);
    $brandingOrganization = $academyBranding->organization(request());
    $academyLightLogo = $brandingOrganization
        ? $academyBranding->logoUrl(request(), 'light')
        : null;
    $academyDarkLogo = $brandingOrganization
        ? $academyBranding->logoUrl(request(), 'dark')
        : null;
@endphp

<aside class="management-sidebar">

    <a href="{{ route('admin.dashboard') }}"
       class="sidebar-brand">

        @if(!$brandingOrganization)
<img
            src="{{ asset('images/branding/logo-light-normalized.png') }}"
            class="sidebar-logo logo-light"
            alt="One Martial Art">
@elseif($academyLightLogo)
<img
            src="{{ $academyLightLogo }}"
            class="sidebar-logo logo-light"
            alt="{{ $brandingOrganization->name }}">
@endif

        @if(!$brandingOrganization)
<img
            src="{{ asset('images/branding/logo-dark-normalized.png') }}"
            class="sidebar-logo logo-dark"
            alt="One Martial Art">
@elseif($academyDarkLogo)
<img
            src="{{ $academyDarkLogo }}"
            class="sidebar-logo logo-dark"
            alt="{{ $brandingOrganization->name }}">
@endif

        @if($brandingOrganization)
<strong>{{ $brandingOrganization->name }}</strong>
@endif
<span class="sidebar-brand-caption">
            MANAGEMENT SYSTEM
        </span>

    </a>

    <div class="sidebar-section-label"
         data-en="WORKSPACE"
         data-zh="管理工作台">
        WORKSPACE
    </div>

    <nav class="sidebar-navigation">
        @php
            $activeRole = request()
                ->attributes
                ->get('active_role');

            $academyEnabled =
                config('organization.authorization_enabled', false)
                && auth()->check()
                && !auth()->user()->isDeveloper()
                && in_array(
                    $activeRole,
                    ['owner', 'admin', 'coach'],
                    true
                );

            $academyNavigation = [
                'Coaches' => [
                    'route' => 'academy.coaching.index',
                    'patterns' => [
                        'academy.coaching.*',
                        'academy.operations.schedule',
                    ],
                    'roles' => ['owner', 'admin', 'coach'],
                ],

                'Attendance' => [
                    'route' => 'academy.attendance.index',
                    'patterns' => [
                        'academy.attendance.*',
                        'academy.operations.history',
                    ],
                    'roles' => ['owner', 'admin', 'coach'],
                ],

                'Teaching Records' => [
                    'route' => 'academy.teaching.index',
                    'patterns' => ['academy.teaching.*'],
                    'roles' => ['owner', 'admin', 'coach'],
                ],

                'Payroll' => [
                    'route' => 'academy.operations.payroll',
                    'patterns' => ['academy.operations.payroll'],
                    'roles' => ['owner', 'coach'],
                ],

                'Settings' => [
                    'route' => 'academy.settings.show',
                    'patterns' => [
                        'academy.settings.*',
                        'academy.ownership.*',
                    ],
                    'roles' => ['owner'],
                ],
            ];
        @endphp

        @foreach(config('management.navigation', []) as $item)

            @php
                $menuRoute = $item['route'];
                $menuPatterns = [$item['route']];

                $menuVisible =
                    \Illuminate\Support\Facades\Gate::allows(
                        $item['permission']
                    );

                $menuAvailable =
                    \Illuminate\Support\Facades\Route::has(
                        $menuRoute
                    );

                $mapped =
                    $academyNavigation[$item['label']] ?? null;

                if ($mapped !== null && $academyEnabled) {

                    $allowed = in_array(
                        $activeRole,
                        $mapped['roles'],
                        true
                    );

                    $menuVisible = $allowed;
                    $menuRoute = $mapped['route'];
                    $menuPatterns = $mapped['patterns'];

                    $menuAvailable =
                        $allowed
                        && \Illuminate\Support\Facades\Route::has(
                            $menuRoute
                        );

                    if ($item['label'] === 'Settings') {

                        $menuVisible =
                            $menuVisible
                            || \Illuminate\Support\Facades\Gate::allows(
                                $item['permission']
                            );

                        $menuAvailable =
                            $menuAvailable
                            && app(
                                \App\Services\AcademyOwnershipService::class
                            )->canManageOwnership(auth()->user());
                    }
                }
            @endphp

            @if($menuVisible)

                @if($menuAvailable)

                    <a href="{{ route($menuRoute) }}"
                       class="sidebar-link {{ request()->routeIs(...$menuPatterns) ? 'active' : '' }}"
                       @if(request()->routeIs(...$menuPatterns))
                           aria-current="page"
                       @endif>

                        <x-management.icon :name="$item['icon']" />

                        <span data-en="{{ $item['label'] }}"
                              data-zh="{{ $item['zh'] }}">
                            {{ $item['label'] }}
                        </span>

                    </a>

                @else

                    <div class="sidebar-link unavailable"
                         aria-disabled="true">

                        <x-management.icon :name="$item['icon']" />

                        <span data-en="{{ $item['label'] }}"
                              data-zh="{{ $item['zh'] }}">
                            {{ $item['label'] }}
                        </span>

                        <small class="coming-soon-label"
                               data-en="Soon"
                               data-zh="即将">
                            Soon
                        </small>

                    </div>

                @endif

            @endif

        @endforeach

    </nav>

    <div class="sidebar-bottom">

        <div class="sidebar-branch">

            <span class="branch-indicator"></span>

            <div>
                <strong>{{ $brandingOrganization?->name ?? '1MA Digital' }}</strong>
                @if($brandingOrganization)
                    <small>{{ $brandingOrganization->timezone }}</small>
                @endif
            </div>

        </div>

        <small class="sidebar-version">
            1MA Digital · v0.1.0
        </small>

    </div>

</aside>
