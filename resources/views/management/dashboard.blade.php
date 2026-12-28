@extends('layouts.management')

@section('title', 'Dashboard | 1MA Digital')

@section('content')
@if(config('organization.authorization_enabled') && in_array(request()->attributes->get('active_role'), ['owner','admin','coach'], true) && !auth()->user()->isDeveloper() && \Illuminate\Support\Facades\Schema::hasColumn('receiving_bank_accounts', 'is_default'))
<div class="mb-4"><a class="underline" href="{{ route('bank.accounts.show','personal') }}">My Bank Account Settings / 我的收款账户</a></div>
@endif

@php
    $dashboardAppearance = app(
        \App\Services\AcademyAppearanceService::class
    )->resolve(request());
@endphp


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

    <section class="dashboard-section">

        <h2 data-en="Overview" data-zh="数据总览">
            Overview
        </h2>

        <div class="dashboard-stat-grid">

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

            @can('payments.view')
                <x-management.stat-card
                    label="Pending Payments"
                    zh="待审核付款"
                    icon="wallet"
                />
            @endcan

            @if(!($dashboardMetrics['enabled'] ?? false) || ($dashboardMetrics['role'] ?? null) === 'coach')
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

            @if(!($dashboardMetrics['enabled'] ?? false) || ($dashboardMetrics['role'] ?? null) === 'coach')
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

        </div>

    </section>

    <section class="dashboard-section">

        <h2 data-en="Quick Actions"
            data-zh="快捷操作">
            Quick Actions
        </h2>

        <div class="dashboard-action-grid">

            @can('attendance.create')
                <x-management.quick-action
                    label="Take Attendance"
                    zh="学生点名"
                    icon="attendance"
                    :route-name="($dashboardMetrics['enabled'] ?? false) ? 'academy.attendance.index' : 'admin.attendance.create'"
                />
            @endcan

            @can('teaching.check-in')
                <x-management.quick-action
                    label="Teaching Check-in"
                    zh="教练签到"
                    icon="clipboard"
                    :route-name="($dashboardMetrics['enabled'] ?? false) ? 'academy.teaching.index' : 'admin.teaching.check-in'"
                />
            @endcan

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

            @can('students.create')
                <x-management.quick-action
                    label="Add Student"
                    zh="新增学生"
                    icon="plus"
                    route-name="admin.students.create"
                />
            @endcan

            @can('payments.approve')
                <x-management.quick-action
                    label="Review Payments"
                    zh="审核付款"
                    icon="wallet"
                    route-name="admin.payments.index"
                />
            @endcan

            @can('notifications.send')
                <x-management.quick-action
                    label="Send Announcement"
                    zh="发送公告"
                    icon="bell"
                    route-name="admin.notifications.create"
                />
            @endcan

            @can('staff.create-coach')
                <x-management.quick-action
                    label="Add Staff"
                    zh="新增工作人员"
                    icon="shield"
                    route-name="admin.staff.create"
                />
            @endcan

        </div>

    </section>

    <div class="dashboard-detail-grid">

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

        @can('notifications.view')

            <section class="dashboard-panel">

                <div class="dashboard-panel-header">
                    <h2 data-en="Notifications"
                        data-zh="通知中心">
                        Notifications
                    </h2>
                </div>

                <div class="dashboard-empty-state">

                    <div class="empty-state-icon">
                        <x-management.icon name="bell" />
                    </div>

                    <strong data-en="Stay updated"
                            data-zh="掌握最新消息">
                        Stay updated
                    </strong>

                    <p data-en="Your announcements and important updates will appear here."
                       data-zh="公告及重要通知将在这里显示。">
                        Your announcements and important
                        updates will appear here.
                    </p>

                </div>

            </section>

        @endcan

    </div>

</div>

@endsection
