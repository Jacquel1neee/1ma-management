@php

    $mobileItems = [

        [
            'label' => 'Home',
            'zh' => '首页',
            'icon' => 'dashboard',
            'permission' => 'dashboard.view',
            'route' => 'admin.dashboard',
        ],

        [
            'label' => 'Attendance',
            'zh' => '点名',
            'icon' => 'attendance',
            'permission' => 'attendance.view',
            'route' => 'admin.attendance.index',
        ],

        [
            'label' => 'Students',
            'zh' => '学生',
            'icon' => 'users',
            'permission' => 'students.view',
            'route' => 'admin.students.index',
        ],

        [
            'label' => 'Alerts',
            'zh' => '通知',
            'icon' => 'bell',
            'permission' => 'notifications.view',
            'route' => 'admin.notifications.index',
        ],

    ];

@endphp

<nav class="management-mobile-nav"
     aria-label="Mobile navigation">

    @foreach(
        app(\App\Services\ManagementNavigationService::class)
            ->items(request(), $mobileItems)
        as $item
    )



            @if($item['available'])

                <a href="{{ route($item['route']) }}"
                   class="mobile-nav-item {{ $item['active'] ? 'active' : '' }}"
                   @if($item['active'])
                       aria-current="page"
                   @endif>

                    <x-management.icon :name="$item['icon']" />

                    <span data-en="{{ $item['label'] }}"
                          data-zh="{{ $item['zh'] }}">
                        {{ $item['label'] }}
                    </span>

                </a>

            @else

                <button type="button"
                        class="mobile-nav-item unavailable"
                        disabled>

                    <x-management.icon :name="$item['icon']" />

                    <span data-en="{{ $item['label'] }}"
                          data-zh="{{ $item['zh'] }}">
                        {{ $item['label'] }}
                    </span>

                </button>

            @endif



    @endforeach

    <details class="mobile-more">

        <summary class="mobile-nav-item">

            <x-management.icon name="menu" />

            <span data-en="More" data-zh="更多">
                More
            </span>

        </summary>

        <div class="mobile-more-panel">

            <h2 data-en="Management Menu"
                data-zh="管理菜单">
                Management Menu
            </h2>

            <div class="mobile-more-grid">

                @foreach(
                    app(\App\Services\ManagementNavigationService::class)
                        ->items(request(), config('management.navigation', []))
                    as $item
                )



                        @if($item['available'])

                            <a href="{{ route($item['route']) }}"
                               class="mobile-more-item">

                                <x-management.icon :name="$item['icon']" />

                                <span data-en="{{ $item['label'] }}"
                                      data-zh="{{ $item['zh'] }}">
                                    {{ $item['label'] }}
                                </span>

                            </a>

                        @else

                            <div class="mobile-more-item unavailable"
                                 aria-disabled="true">

                                <x-management.icon :name="$item['icon']" />

                                <span data-en="{{ $item['label'] }}"
                                      data-zh="{{ $item['zh'] }}">
                                    {{ $item['label'] }}
                                </span>

                                <small data-en="Soon"
                                       data-zh="即将">
                                    Soon
                                </small>

                            </div>

                        @endif



                @endforeach

            </div>

        </div>

    </details>

</nav>
