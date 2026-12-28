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
            @if(
                \Illuminate\Support\Facades\Route::has('academy.settings.show')
                && auth()->check()
                && app(\App\Services\AcademyOwnershipService::class)
                    ->canManageOwnership(auth()->user())
            )
                <a href="{{ route('academy.settings.show') }}"
                   class="sidebar-link">
                    <span data-en="Academy Settings"
                          data-zh="道馆设置">
                        Academy Settings
                    </span>
                </a>
            @endif


        @foreach(config('management.navigation', []) as $item)

            @can($item['permission'])

                @if(\Illuminate\Support\Facades\Route::has($item['route']))

                    <a href="{{ route($item['route']) }}"
                       class="sidebar-link {{ request()->routeIs($item['route']) ? 'active' : '' }}"
                       @if(request()->routeIs($item['route']))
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

            @endcan

        @endforeach

        @php
            $academyMenuRole = request()->attributes->get('active_role');

            $academyMenuEnabled =
                config('organization.authorization_enabled', false)
                && auth()->check()
                && !auth()->user()->isDeveloper()
                && in_array(
                    $academyMenuRole,
                    ['owner', 'admin', 'coach'],
                    true
                );

            $academyMenuItems = [
                [
                    'route' => 'academy.coaching.index',
                    'pattern' => 'academy.coaching.*',
                    'label' => 'Coaching & Classes',
                    'zh' => '教练与课程',
                    'roles' => ['owner', 'admin', 'coach'],
                ],
                [
                    'route' => 'academy.operations.schedule',
                    'pattern' => 'academy.operations.schedule',
                    'label' => 'Schedule & Holidays',
                    'zh' => '课堂与假期',
                    'roles' => ['owner', 'admin'],
                ],
                [
                    'route' => 'academy.attendance.index',
                    'pattern' => 'academy.attendance.*',
                    'label' => 'Student Attendance',
                    'zh' => '学生出席记录',
                    'roles' => ['owner', 'admin', 'coach'],
                ],
                [
                    'route' => 'academy.teaching.index',
                    'pattern' => 'academy.teaching.*',
                    'label' => 'Coach Attendance',
                    'zh' => '教练教学记录',
                    'roles' => ['owner', 'admin', 'coach'],
                ],
                [
                    'route' => 'academy.operations.payroll',
                    'pattern' => 'academy.operations.payroll',
                    'label' => 'Payroll',
                    'zh' => '薪资管理',
                    'roles' => ['owner', 'coach'],
                ],
                [
                    'route' => 'academy.ownership.show',
                    'pattern' => 'academy.ownership.*',
                    'label' => 'Academy Ownership',
                    'zh' => '道馆所有权',
                    'roles' => ['owner'],
                ],
            ];
        @endphp

        @if($academyMenuEnabled)
            @foreach($academyMenuItems as $academyItem)
                @if(
                    in_array(
                        $academyMenuRole,
                        $academyItem['roles'],
                        true
                    )
                    && \Illuminate\Support\Facades\Route::has(
                        $academyItem['route']
                    )
                    && (
                        $academyItem['route'] !== 'academy.ownership.show'
                        || app(\App\Services\AcademyOwnershipService::class)
                            ->canManageOwnership(auth()->user())
                    )
                )
                    <a href="{{ route($academyItem['route']) }}"
                       class="sidebar-link {{ request()->routeIs($academyItem['pattern']) ? 'active' : '' }}"
                       @if(request()->routeIs($academyItem['pattern']))
                           aria-current="page"
                       @endif>

                        <x-management.icon name="users" />

                        <span data-en="{{ $academyItem['label'] }}"
                              data-zh="{{ $academyItem['zh'] }}">
                            {{ $academyItem['label'] }}
                        </span>
                    </a>
                @endif
            @endforeach
        @endif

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
