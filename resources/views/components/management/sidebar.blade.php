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


<style>
.management-sidebar .sidebar-navigation {
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-width: thin;
    padding-bottom: 16px;
}
.management-sidebar .sidebar-link {
    flex-shrink: 0;
    min-height: 44px;
}
.management-sidebar .sidebar-link.active {
    font-weight: 700;
}
.management-sidebar .sidebar-brand {
    flex-shrink: 0;
}
.management-sidebar .sidebar-bottom {
    flex-shrink: 0;
}
@media (max-height: 850px) {
    .management-sidebar .sidebar-logo {
        height: 68px;
        width: 130px;
    }
    .management-sidebar .sidebar-brand {
        padding-bottom: 12px;
    }
    .management-sidebar .sidebar-link {
        min-height: 40px;
        padding-top: 9px;
        padding-bottom: 9px;
    }
}
</style>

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


    @php
        $uiSidebarItems = app(
            \App\Services\ManagementNavigationService::class
        )->items(
            request(),
            config('management.navigation', [])
        );

        $uiSidebarGroups = [
            'overview' => [
                'en' => 'Overview',
                'zh' => '概览',
                'items' => [],
            ],
            'academy' => [
                'en' => 'Academy',
                'zh' => '道馆管理',
                'items' => [],
            ],
            'finance' => [
                'en' => 'Finance',
                'zh' => '财务管理',
                'items' => [],
            ],
            'activities' => [
                'en' => 'Activities',
                'zh' => '考试与活动',
                'items' => [],
            ],
            'administration' => [
                'en' => 'Administration',
                'zh' => '系统管理',
                'items' => [],
            ],
        ];

        foreach ($uiSidebarItems as $uiItem) {
            if (
                ! ($uiItem['available'] ?? false)
                || ! \Illuminate\Support\Facades\Route::has(
                    $uiItem['route']
                )
            ) {
                continue;
            }

            $uiGroup = match ($uiItem['label']) {
                'Dashboard' => 'overview',

                'Students',
                'Coaches',
                'Attendance',
                'Teaching Records' => 'academy',

                'Membership',
                'Payments',
                'Payment Settlement',
                'Outgoing Settlement',
                'Payroll' => 'finance',

                'Grading',
                'Grading Review',
                'Competitions',
                'Competition Review',
                'Store',
                'Equipment' => 'activities',

                default => 'administration',
            };

            $uiSidebarGroups[$uiGroup]['items'][] = $uiItem;
        }
    @endphp

    <style>
        .management-sidebar .sidebar-navigation.ui-grouped {
            gap: 0;
            padding: 0 2px 18px;
            min-height: 0;
            overflow-y: auto;
            scrollbar-width: thin;
        }

        .management-sidebar .ui-nav-group {
            flex-shrink: 0;
            margin: 0 0 13px;
        }

        .management-sidebar .ui-nav-heading {
            display: block;
            padding: 9px 13px 7px;
            color: var(--muted, #92929c);
            font-size: 10px;
            font-weight: 700;
            line-height: 1.4;
            letter-spacing: 1.25px;
            text-transform: uppercase;
        }

        .management-sidebar .ui-grouped .sidebar-link {
            display: flex;
            align-items: center;
            min-height: 42px;
            padding: 10px 13px;
            margin: 2px 0;
            border-radius: 11px;
            gap: 12px;
            font-size: 13px;
            font-weight: 550;
            transition: background .16s ease, color .16s ease;
        }

        .management-sidebar .ui-grouped .sidebar-link:hover {
            background: color-mix(
                in srgb, var(--brand) 7%, transparent
            );
        }

        .management-sidebar .ui-grouped .sidebar-link.active {
            color: var(--brand);
            background: color-mix(
                in srgb, var(--brand) 12%, transparent
            );
            font-weight: 700;
        }

        .management-sidebar .ui-grouped .management-icon {
            width: 19px;
            height: 19px;
        }

        .management-sidebar .sidebar-logo {
            max-height: 85px;
        }

        .management-sidebar .sidebar-brand {
            padding-bottom: 13px;
        }

        .management-sidebar .sidebar-version {
            opacity: .65;
            font-size: 10px;
        }

        @media(max-height: 800px) {
            .management-sidebar .sidebar-logo {
                max-height: 58px;
            }

            .management-sidebar .ui-grouped .sidebar-link {
                min-height: 38px;
                padding-top: 8px;
                padding-bottom: 8px;
            }

            .management-sidebar .ui-nav-group {
                margin-bottom: 7px;
            }
        }
    </style>

    <nav class="sidebar-navigation ui-grouped"
         data-ui="grouped-sidebar"
         aria-label="Academy navigation">

        @foreach($uiSidebarGroups as $uiGroup)

            @if(count($uiGroup['items']) > 0)

                <div class="ui-nav-group">

                    <span class="ui-nav-heading"
                          data-en="{{ $uiGroup['en'] }}"
                          data-zh="{{ $uiGroup['zh'] }}">
                        {{ $uiGroup['en'] }}
                    </span>

                    @foreach($uiGroup['items'] as $item)

                        <a href="{{ route($item['route']) }}"
                           class="sidebar-link {{ $item['active'] ? 'active' : '' }}"
                           @if($item['active'])
                               aria-current="page"
                           @endif>

                            <x-management.icon :name="$item['icon']" />

                            <span data-en="{{ $item['label'] }}"
                                  data-zh="{{ $item['zh'] }}">
                                {{ $item['label'] }}
                            </span>

                        </a>

                    @endforeach

                </div>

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
