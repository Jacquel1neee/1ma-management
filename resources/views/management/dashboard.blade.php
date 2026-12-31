@extends('layouts.management')

@section('title', 'Dashboard | 1MA Digital')

@section('content')


@php
    $dashboardAppearance = app(
        \App\Services\AcademyAppearanceService::class
    )->resolve(request());
@endphp



@php
    $uiNavigation = collect(
        app(\App\Services\ManagementNavigationService::class)
            ->items(request(), config('management.navigation', []))
    )->filter(
        fn ($item) => ($item['available'] ?? false)
            && \Illuminate\Support\Facades\Route::has($item['route'])
    )->keyBy('route');

    $uiRole = $dashboardMetrics['role'] ?? null;
@endphp

<style>
.dashboard-page .ui-notice-list {
    display: grid;
    gap: 0;
}
.dashboard-page .ui-notice-row {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px 0;
    border-bottom: 1px solid var(--border);
}
.dashboard-page .ui-notice-row:last-child {
    border-bottom: 0;
}
.dashboard-page .ui-notice-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex: 0 0 8px;
    background: var(--border);
}
.dashboard-page .ui-notice-dot.unread {
    background: var(--brand);
}
.dashboard-page .ui-notice-title {
    font-size: 14px;
    font-weight: 600;
    overflow-wrap: anywhere;
}
.dashboard-page .ui-notice-link {
    color: var(--brand);
    font-size: 14px;
    font-weight: 600;
}
.dashboard-page .ui-notice-empty {
    padding: 28px 0;
    opacity: .7;
}
.dashboard-page .ui-stat-link {
    display: block;
    min-width: 0;
}
.dashboard-page .ui-stat-link .dashboard-stat-card {
    height: 100%;
}
.dashboard-page .ui-stat-link:hover .dashboard-stat-card {
    border-color: var(--brand);
}
</style>

<div class="dashboard-page">

    <section class="dashboard-welcome">

        <div>

            <p class="dashboard-date">
                {{ now()->format('l, d F Y') }}
            </p>

            <h1>
                <span data-en="Welcome back,"
                      data-zh="欢迎回来，">
                    Welcome back,
                </span>

                {{ auth()->user()->name }}!
            </h1>

            <p class="dashboard-description">
                    @if($dashboardAppearance['organization_id'])
                        {{ $dashboardAppearance['locale'] === 'zh'
                            ? '欢迎来到管理工作台。'
                            : 'Welcome to your academy workspace.' }}
                        {{ $dashboardAppearance['name'] }}
                    @else
                        <span data-en="Here's your One Martial Art workspace."
                              data-zh="欢迎来到一武馆管理工作台。">
                            Here's your One Martial Art workspace.
                        </span>
                    @endif
                </p>

        </div>

        <div class="dashboard-location">
            <span class="branch-indicator"></span>
                {{ $dashboardAppearance['organization_id']
                    ? $dashboardAppearance['name']
                    : 'Sungai Long' }}
        </div>

    </section>

    @if(
        $uiRole === 'owner'
        && $uiNavigation->has('academy.equipment.index')
        && \Illuminate\Support\Facades\Route::has('academy.equipment.catalog')
        && app(\App\Services\OrganizationAuthorization::class)->allows(
            request()->user(),
            request()->session(),
            'store.manage-products'
        )
    )
        <section class="dashboard-section"
                 data-ui="equipment-owner-entry">

            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:15px">
                <h2 style="font-size:20px;font-weight:700;margin:0"
                    data-en="Equipment"
                    data-zh="装备管理">
                    Equipment
                </h2>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:14px">

                <a class="dashboard-quick-action"
                   href="{{ route('academy.equipment.catalog') }}"
                   data-ui="equipment-catalog-shortcut">

                    <div class="quick-action-icon">
                        <x-management.icon name="store" />
                    </div>

                    <span data-en="Product catalog"
                          data-zh="商品管理">
                        Product catalog
                    </span>

                    <x-management.icon name="arrow-right" />
                </a>

                <a class="dashboard-quick-action"
                   href="{{ route('academy.equipment.index') }}"
                   data-ui="equipment-orders-shortcut">

                    <div class="quick-action-icon">
                        <x-management.icon name="store" />
                    </div>

                    <span data-en="Equipment orders"
                          data-zh="装备订单">
                        Equipment orders
                    </span>

                    <x-management.icon name="arrow-right" />
                </a>

                <a class="dashboard-quick-action"
                   href="{{ route('academy.equipment.index',['status'=>'paid']) }}"
                   data-ui="equipment-purchase-shortcut">

                    <div class="quick-action-icon">
                        <x-management.icon name="store" />
                    </div>

                    <span data-en="Purchase list"
                          data-zh="代购清单">
                        Purchase list
                    </span>

                    <x-management.icon name="arrow-right" />
                </a>

            </div>
        </section>
    @endif


    <section class="dashboard-section">

        <h2 data-en="Overview" data-zh="数据总览">
            Overview
        </h2>

        <div class="dashboard-stat-grid">

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'students'))
@can('students.view')
                <x-management.stat-card
                    label="Active Students"
                    zh="活跃学生"
                    icon="users"

                    :value="$dashboardMetrics['students'] ?? '—'"
                    :caption="($dashboardMetrics['students'] ?? null) !== null ? 'Active academy students' : 'Awaiting data'"
                    :caption-zh="($dashboardMetrics['students'] ?? null) !== null ? '活跃学生' : '等待数据'"
                />
            @endcan
@endif

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'coaching'))
@can('coaches.view')
                <x-management.stat-card
                    label="Active Coaches"
                    zh="活跃教练"
                    icon="coach"

                    :value="$dashboardMetrics['coaches'] ?? '—'"
                    :caption="($dashboardMetrics['coaches'] ?? null) !== null ? 'Active academy coaches' : 'Awaiting data'"
                    :caption-zh="($dashboardMetrics['coaches'] ?? null) !== null ? '活跃教练' : '等待数据'"
                />
            @endcan
@endif

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'attendance'))
@can('attendance.view')
                <x-management.stat-card
                    label="Today's Attendance"
                    zh="今日出席"
                    icon="attendance"

                    :value="$dashboardMetrics['attendance'] ?? '—'"
                    :caption="($dashboardMetrics['attendance'] ?? null) !== null ? 'Present and late records' : 'Awaiting data'"
                    :caption-zh="($dashboardMetrics['attendance'] ?? null) !== null ? '出席及迟到记录' : '等待数据'"
                />
            @endcan
@endif

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'finance'))
@can('payments.view')
                @if(
                    ($dashboardMetrics['pending_payments'] ?? null) !== null
                    && $uiNavigation->has('academy.payments.index')
                )
                    <a class="ui-stat-link"
                       data-ui="pending-payments"
                       href="{{ route('academy.payments.index', ['status' => 'pending']) }}">
                        <x-management.stat-card
                            label="Pending Payments"
                            zh="待审核付款"
                            icon="wallet"
                            :value="$dashboardMetrics['pending_payments']"
                            caption="Awaiting your review"
                            caption-zh="等待你审核的付款"
                        />
                    </a>
                @endif
            @endcan
@endif

            @if(!($dashboardMetrics['enabled'] ?? false) || ($dashboardMetrics['role'] ?? null) === 'coach')
            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'teaching'))
@can('teaching.view-own')
                <x-management.stat-card
                    label="My Teaching Sessions"
                    zh="我的教学堂数"
                    icon="clipboard"

                    :value="$dashboardMetrics['teaching'] ?? '—'"
                    :caption="($dashboardMetrics['teaching'] ?? null) !== null ? 'Submitted this month' : 'Awaiting data'"
                    :caption-zh="($dashboardMetrics['teaching'] ?? null) !== null ? '本月教学记录' : '等待数据'"
                />
            @endcan
@endif
            @endif

            @if(!($dashboardMetrics['enabled'] ?? false) || ($dashboardMetrics['role'] ?? null) === 'coach')
            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'payroll'))
@can('payroll.view-own')
                <x-management.stat-card
                    label="My Monthly Earnings"
                    zh="我的本月薪资"
                    icon="card"

                    :value="$dashboardMetrics['earnings'] ?? '—'"
                    :caption="($dashboardMetrics['earnings'] ?? null) !== null ? 'Approved, not necessarily paid' : 'Awaiting data'"
                    :caption-zh="($dashboardMetrics['earnings'] ?? null) !== null ? '已批准，未必已支付' : '等待数据'"
                />
            @endcan
@endif
            @endif

        </div>

    </section>

    <section class="dashboard-section">

        <h2 data-en="Quick Actions"
            data-zh="快捷操作">
            Quick Actions
        </h2>

        <div class="dashboard-action-grid" id="ui-primary-actions">

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'attendance'))
@can('attendance.create')
                <x-management.quick-action
                    label="Take Attendance"
                    zh="学生点名"
                    icon="attendance"
                    :route-name="($dashboardMetrics['enabled'] ?? false) ? 'academy.attendance.index' : 'admin.attendance.create'"
                />
            @endcan
@endif

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'teaching'))
@can('teaching.check-in')
                <x-management.quick-action
                    label="Teaching Check-in"
                    zh="教练签到"
                    icon="clipboard"
                    :route-name="($dashboardMetrics['enabled'] ?? false) ? 'academy.teaching.index' : 'admin.teaching.check-in'"
                />
            @endcan
@endif

            @if(
                ($dashboardMetrics['enabled'] ?? false)
                && in_array(
                    $dashboardMetrics['role'],
                    ['owner', 'admin'],
                    true
                )
            )
                <x-management.quick-action
                    label="Manage Classes"
                    zh="课堂管理"
                    icon="coach"
                    route-name="academy.coaching.index"
                />

                <x-management.quick-action
                    label="Schedule & Holidays"
                    zh="课程与假期"
                    icon="attendance"
                    route-name="academy.operations.schedule"
                />
            @endif

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'students'))
@can('students.create')
                <x-management.quick-action
                    label="Add Student"
                    zh="新增学生"
                    icon="plus"
                    route-name="admin.students.create"
                />
            @endcan
@endif

            @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'finance'))
@can('payments.approve')
                @if(
                    $uiRole === 'owner'
                    && $uiNavigation->has('academy.payments.index')
                    && ($dashboardMetrics['pending_payments'] ?? null) !== null
                )
                    <x-management.quick-action
                        label="Review Payments"
                        zh="审核付款"
                        icon="wallet"
                        route-name="academy.payments.index"
                    />
                @endif
            @endcan
@endif

            @can('notifications.view')
                @if($uiNavigation->has('academy.notifications.index'))
                    <x-management.quick-action
                        label="Notification Inbox"
                        zh="通知中心"
                        icon="bell"
                        route-name="academy.notifications.index"
                    />
                @endif
            @endcan

            @foreach([
                'academy.grading.index',
                'academy.grading.review',
                'academy.competitions.index',
                'academy.competitions.review',
                'academy.memberships.index',
                'academy.settings.show',
            ] as $shortcutRoute)
                @if($uiNavigation->has($shortcutRoute))
                    @php
                        $shortcut = $uiNavigation->get($shortcutRoute);
                    @endphp
                    <x-management.quick-action
                        :label="$shortcut['label']"
                        :zh="$shortcut['zh']"
                        :icon="$shortcut['icon']"
                        :route-name="$shortcutRoute"
                    />
                @endif
            @endforeach

            @if(
                ($dashboardMetrics['enabled'] ?? false)
                && in_array($uiRole, ['owner', 'admin', 'coach'], true)
                && \Illuminate\Support\Facades\Route::has('bank.accounts.show')
                && \Illuminate\Support\Facades\Schema::hasColumn(
                    'receiving_bank_accounts', 'is_default'
                )
            )
                <a class="dashboard-quick-action"
                   href="{{ route('bank.accounts.show', 'personal') }}">
                    <div class="quick-action-icon">
                        <x-management.icon name="wallet" />
                    </div>
                    <span data-en="My Bank Account Settings"
                          data-zh="我的收款账户">
                        My Bank Account Settings
                    </span>
                    <x-management.icon name="arrow-right" />
                </a>
            @endif

            @can('staff.create-coach')
                <x-management.quick-action
                    label="Add Staff"
                    zh="新增工作人员"
                    icon="shield"
                    route-name="admin.staff.create"
                />
            @endcan

        </div>


        <details class="ui-more-actions"
                 id="ui-more-actions"
                 hidden>

            <summary>
                <span class="ui-more-label"
                      data-en="More Actions"
                      data-zh="更多操作">More Actions</span>

                <span class="ui-more-count"
                      id="ui-more-count"></span>

                <span class="ui-more-arrow"
                      aria-hidden="true">⌄</span>
            </summary>

            <div class="dashboard-action-grid"
                 id="ui-secondary-actions">
            </div>

        </details>

        <style>
            .dashboard-page .dashboard-section {
                margin-bottom: 26px;
            }

            .dashboard-page .dashboard-action-grid {
                grid-template-columns: repeat(
                    3, minmax(0, 1fr)
                );
                gap: 12px;
            }

            .dashboard-page .dashboard-quick-action {
                min-height: 76px;
                padding: 15px;
                border-radius: 16px;
                transition:
                    transform .16s ease,
                    border-color .16s ease,
                    background .16s ease;
            }

            .dashboard-page a.dashboard-quick-action:hover {
                transform: translateY(-2px);
                border-color: var(--brand);
            }

            .dashboard-page .quick-action-icon {
                width: 42px;
                height: 42px;
                flex-shrink: 0;
                border-radius: 12px;
            }

            .dashboard-page .dashboard-quick-action > span {
                font-size: 14px;
                font-weight: 600;
                overflow-wrap: anywhere;
            }

            .dashboard-page .ui-more-actions {
                margin-top: 13px;
                border-radius: 15px;
                border: 1px solid var(--border);
                background: var(--surface);
            }

            .dashboard-page .ui-more-actions[hidden] {
                display: none !important;
            }

            .dashboard-page .ui-more-actions summary {
                display: flex;
                align-items: center;
                gap: 10px;
                padding: 16px 19px;
                list-style: none;
                cursor: pointer;
                font-size: 14px;
                font-weight: 600;
                border-radius: 15px;
            }

            .ui-more-actions summary::-webkit-details-marker {
                display: none;
            }

            .dashboard-page .ui-more-count {
                padding: 3px 9px;
                border-radius: 100px;
                font-size: 12px;
                color: var(--brand);
                background: color-mix(
                    in srgb, var(--brand) 10%, transparent
                );
            }

            .dashboard-page .ui-more-arrow {
                margin-left: auto;
                font-size: 19px;
                transition: transform .18s ease;
            }

            .dashboard-page .ui-more-actions[open] .ui-more-arrow {
                transform: rotate(180deg);
            }

            .dashboard-page #ui-secondary-actions {
                padding: 0 15px 15px;
            }

            @media(max-width: 1100px) {
                .dashboard-page .dashboard-action-grid {
                    grid-template-columns: repeat(
                        2, minmax(0, 1fr)
                    );
                }
            }

            @media(max-width: 580px) {
                .dashboard-page .dashboard-action-grid {
                    grid-template-columns: repeat(
                        2, minmax(0, 1fr)
                    );
                    gap: 10px;
                }

                .dashboard-page .dashboard-quick-action {
                    min-height: 102px;
                    padding: 13px;
                    align-items: flex-start;
                    flex-direction: column;
                    gap: 10px;
                }

                .dashboard-page .dashboard-quick-action > span {
                    font-size: 13px;
                }

                .dashboard-page .dashboard-quick-action
                > .management-icon:last-child {
                    display: none;
                }

                .dashboard-page .quick-action-icon {
                    height: 36px;
                    width: 36px;
                }
            }

            @media(max-width: 340px) {
                .dashboard-page .dashboard-action-grid {
                    grid-template-columns: 1fr;
                }
            }

            @media(prefers-reduced-motion: reduce) {
                .dashboard-page .dashboard-quick-action {
                    transition: none;
                }
            }
        </style>

        <script>
        (() => {
            const primary = document.getElementById(
                'ui-primary-actions'
            );

            const secondary = document.getElementById(
                'ui-secondary-actions'
            );

            const more = document.getElementById(
                'ui-more-actions'
            );

            const count = document.getElementById(
                'ui-more-count'
            );

            if (!primary || !secondary || !more || !count) {
                return;
            }

            const actions = Array.from(
                primary.querySelectorAll(
                    ':scope > .dashboard-quick-action'
                )
            );

            if (actions.length <= 6) {
                return;
            }

            const available = actions.filter(
                action => action.matches('a[href]')
            );

            const unavailable = actions.filter(
                action => !action.matches('a[href]')
            );

            const others = [
                ...available.slice(6),
                ...unavailable
            ];

            if (!others.length) {
                return;
            }

            others.forEach(action => {
                secondary.appendChild(action);
            });

            count.textContent = String(others.length);

            more.hidden = false;
        })();
        </script>

</section>

    <div class="dashboard-detail-grid">

        @if(app(\App\Services\AcademyModuleVisibility::class)->module(request(), 'attendance'))
@can('attendance.view')

            <section class="dashboard-panel">

                <div class="dashboard-panel-header">
                    <h2 data-en="Weekly Attendance"
                        data-zh="每周出席统计">
                        Weekly Attendance
                    </h2>
                </div>

                @if(!empty($dashboardMetrics['weekly']))

                    @php
                        $maximum = max(
                            1,
                            ...array_column(
                                $dashboardMetrics['weekly'],
                                'count'
                            )
                        );
                    @endphp

                    <div class="dashboard-attendance-list"
                         aria-label="Attendance records for the last seven days">

                        @foreach($dashboardMetrics['weekly'] as $day)

                            <div class="dashboard-attendance-row">

                                <span>{{ $day['label'] }}</span>

                                <div class="dashboard-attendance-track">
                                    <div class="dashboard-attendance-bar"
                                         style="width: {{ ($day['count'] / $maximum) * 100 }}%">
                                    </div>
                                </div>

                                <strong>{{ $day['count'] }}</strong>

                            </div>

                        @endforeach

                    </div>

                @else

                    <div class="dashboard-empty-state">

                    <div class="empty-state-icon">
                        <x-management.icon name="attendance" />
                    </div>

                    <strong data-en="Attendance insights"
                            data-zh="出席数据分析">
                        Attendance insights
                    </strong>

                    <p data-en="Attendance statistics will appear here once the module is available."
                       data-zh="点名模块开放后，出席统计将显示在这里。">
                        Attendance statistics will appear here
                        once the module is available.
                    </p>

                </div>



                @endif

            </section>

        @endcan
@endif

        @can('notifications.view')
            @if(
                ($dashboardMetrics['notification_unread'] ?? null) !== null
                && $uiNavigation->has('academy.notifications.index')
            )
                <section class="dashboard-panel"
                         data-ui="notification-inbox">
                    <div class="dashboard-panel-header">
                        <h2>
                            <span data-en="Notifications"
                                  data-zh="通知中心">Notifications</span>
                            ({{ $dashboardMetrics['notification_unread'] }})
                        </h2>
                        <a class="ui-notice-link"
                           href="{{ route('academy.notifications.index') }}"
                           data-en="View all"
                           data-zh="查看全部">View all</a>
                    </div>

                    <div class="ui-notice-list">
                        @forelse($dashboardMetrics['recent_notifications'] as $notice)
                            <a class="ui-notice-row"
                               href="{{ route('academy.notifications.index') }}">
                                <span class="ui-notice-dot {{ $notice->read_at === null ? 'unread' : '' }}"
                                      aria-hidden="true"></span>
                                <span class="ui-notice-title">
                                    {{ $notice->title }}
                                </span>
                            </a>
                        @empty
                            <p class="ui-notice-empty"
                               data-en="No notifications yet."
                               data-zh="暂无通知。">
                                No notifications yet.
                            </p>
                        @endforelse
                    </div>
                </section>
            @endif
        @endcan

    </div>

</div>

@endsection
