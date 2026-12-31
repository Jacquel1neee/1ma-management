@php
    $mobileRole = $memberDashboard['role'] ?? null;
    $mobileProfile = $memberDashboard['selected'] ?? null;

    $mobileServices = collect($memberCards ?? [])
        ->keyBy('key');

    $mobileItems = [];

    if (in_array($mobileRole, ['parent', 'student'], true)) {
        $mobileItems[] = [
            'key' => 'home',
            'en' => 'Home',
            'zh' => '首页',
            'href' => '#member-home',
            'path' => 'M3 10 12 3l9 7v10H15v-7H9v7H3z',
        ];

        if ($mobileRole === 'parent') {
            $mobileItems[] = [
                'key' => 'services',
                'en' => 'Services',
                'zh' => '服务',
                'href' => '#member-services',
                'path' => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
            ];

            if ($mobileServices->has('member-payments')) {
                $mobileItems[] = [
                    'key' => 'payments',
                    'en' => 'Payments',
                    'zh' => '付款',
                    'href' => $mobileServices->get('member-payments')['url'],
                    'path' => 'M3 5h18v14H3zM3 10h18M7 15h4',
                ];
            }

            if ($mobileServices->has('equipment-parent-entry')) {
                $mobileItems[] = [
                    'key' => 'store',
                    'en' => 'Store',
                    'zh' => '商城',
                    'href' => $mobileServices->get('equipment-parent-entry')['url'],
                    'path' => 'M5 7h14l2 14H3zM9 9V6a3 3 0 0 1 6 0v3',
                ];
            }
        }

        if ($mobileRole === 'student' && $mobileProfile) {
            $mobileItems[] = [
                'key' => 'profile',
                'en' => 'Profile',
                'zh' => '资料',
                'href' => '#my-children',
                'path' => 'M16 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0M4 21a8 8 0 0 1 16 0',
            ];

            if (!empty($memberDashboard['attendance']['available'])) {
                $mobileItems[] = [
                    'key' => 'attendance',
                    'en' => 'Attendance',
                    'zh' => '出勤',
                    'href' => '#attendance',
                    'path' => 'M4 5h16v16H4zM8 3v4M16 3v4M4 10h16M8 15l3 3 5-5',
                ];
            }

            $mobileAchievement = $memberDashboard['achievements'] ?? [];

            if (
                !empty($mobileAchievement['grading_enabled'])
                || !empty($mobileAchievement['competitions_enabled'])
            ) {
                $mobileItems[] = [
                    'key' => 'progress',
                    'en' => 'Progress',
                    'zh' => '成就',
                    'href' => !empty($mobileAchievement['grading_enabled'])
                        ? '#my-progress'
                        : '#my-achievements',
                    'path' => 'M8 3h8v6a4 4 0 0 1-8 0zM8 5H4v2a4 4 0 0 0 4 4M16 5h4v2a4 4 0 0 1-4 4M12 13v6M8 21h8',
                ];
            }
        }

        $mobileItems[] = [
            'key' => 'account',
            'en' => 'Account',
            'zh' => '账户',
            'href' => '#member-account',
            'path' => 'M16 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0M5 21v-2a7 7 0 0 1 14 0v2',
        ];
    }

    $mobileItems = app(
        \App\Services\AcademyModuleVisibility::class
    )->filterMemberMobile(
        request(),
        $mobileItems,
        $memberCards ?? []
    );
@endphp

@if(count($mobileItems))
    <nav class="member-dock"
         aria-label="Member navigation"
         data-ui="member-mobile-navigation">

        <div class="member-dock-inner">
            @foreach($mobileItems as $item)
                <a href="{{ $item['href'] }}"
                   class="member-dock-link"
                   data-member-tab="{{ $item['key'] }}">

                    <span class="member-dock-icon">
                        <svg width="23"
                             height="23"
                             viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="1.8"
                             stroke-linecap="round"
                             stroke-linejoin="round"
                             aria-hidden="true">
                            <path d="{{ $item['path'] }}"/>
                        </svg>
                    </span>

                    <span class="member-dock-label"
                          data-en="{{ $item['en'] }}"
                          data-zh="{{ $item['zh'] }}">
                        {{ $item['en'] }}
                    </span>
                </a>
            @endforeach
        </div>
    </nav>

    <style>
        .member-dock {
            display: none;
        }

        @media (max-width: 768px) {
            html {
                scroll-padding-top: 16px;
                scroll-padding-bottom:
                    calc(110px + env(safe-area-inset-bottom, 0px));
            }

            .mp-body {
                padding-bottom:
                    calc(96px + env(safe-area-inset-bottom, 0px));
            }

            .member-dock {
                display: block;
                position: fixed;
                z-index: 100;
                left: 0;
                right: 0;
                bottom: 0;
                background: var(--mp-surface);
                border-top: 1px solid var(--mp-border);
                box-shadow: 0 -5px 24px rgba(0, 0, 0, .06);
                padding:
                    7px
                    max(6px, env(safe-area-inset-right, 0px))
                    calc(7px + env(safe-area-inset-bottom, 0px))
                    max(6px, env(safe-area-inset-left, 0px));
            }

            .member-dock-inner {
                display: flex;
                justify-content: space-evenly;
                align-items: stretch;
                width: 100%;
                max-width: 560px;
                margin: 0 auto;
                gap: 2px;
            }

            .member-dock-link {
                display: flex;
                flex: 1 1 0;
                min-width: 0;
                min-height: 58px;
                padding: 3px 1px;
                flex-direction: column;
                justify-content: center;
                align-items: center;
                gap: 4px;
                border-radius: 15px;
                color: var(--mp-muted);
                text-decoration: none;
                touch-action: manipulation;
                -webkit-tap-highlight-color: transparent;
            }

            .member-dock-icon {
                display: grid;
                place-items: center;
                width: 42px;
                height: 30px;
                max-width: 100%;
                border-radius: 12px;
            }

            .member-dock-label {
                font-size: clamp(9px, 2.65vw, 12px);
                font-weight: 650;
                line-height: 1.25;
                text-align: center;
                overflow-wrap: anywhere;
            }

            .member-dock-link:hover,
            .member-dock-link:active,
            .member-dock-link:focus-visible {
                color: var(--brand, #d7192c);
                background: var(--mp-soft);
            }

            .member-dock-link:focus-visible {
                outline: 2px solid var(--brand, #d7192c);
                outline-offset: -2px;
            }

            .mp-body:not(:has(:target))
                .member-dock-link[data-member-tab="home"],
            .mp-body:has(#member-home:target)
                .member-dock-link[data-member-tab="home"],
            .mp-body:has(#member-services:target)
                .member-dock-link[data-member-tab="services"],
            .mp-body:has(#member-account:target)
                .member-dock-link[data-member-tab="account"],
            .mp-body:has(#my-children:target)
                .member-dock-link[data-member-tab="profile"],
            .mp-body:has(#attendance:target)
                .member-dock-link[data-member-tab="attendance"],
            .mp-body:has(#my-progress:target)
                .member-dock-link[data-member-tab="progress"],
            .mp-body:has(#my-achievements:target)
                .member-dock-link[data-member-tab="progress"] {
                color: var(--brand, #d7192c);
            }

            .member-dock-link:active .member-dock-icon {
                background: rgba(215, 25, 44, .1);
            }

            #my-children,
            #membership,
            #my-progress,
            #my-achievements,
            #attendance,
            #member-services,
            #member-account {
                scroll-margin-top: 18px;
            }

            .mp-account {
                margin-bottom: 12px;
            }
        }

        @media (max-width: 360px) {
            .member-dock-label {
                font-size: 9px;
            }

            .member-dock-icon svg {
                width: 21px;
                height: 21px;
            }
        }
    </style>
@endif
