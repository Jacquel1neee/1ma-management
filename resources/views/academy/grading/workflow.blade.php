@php
    $zh = ($organization->locale ?? 'en') === 'zh';

    $t = static fn ($en, $cn) => $zh ? $cn : $en;

    $belt = static fn ($key) =>
        config('academy.belts.'.$key.'.'.($zh ? 'zh' : 'en'), $key);

    $statusLabels = [
        'pending' => $t('Pending review', '等待审核'),
        'approved' => $t('Approved', '已批准'),
        'rejected' => $t('Rejected', '未通过审核'),
        'passed' => $t('Passed', '考试通过'),
        'failed' => $t('Failed', '考试未通过'),
        'absent' => $t('Absent', '缺席'),
    ];

    $messages = [
        'payment_submitted' => $t(
            'Payment proof submitted. Awaiting confirmation.',
            '付款凭证已提交，等待收款人确认。'
        ),
        'notice_read' => $t(
            'Notification marked as read.',
            '通知已标记为已读。'
        ),
        'submitted' => $t('Application submitted.', '报名已提交。'),
        'assigned' => $t('Reviewer updated.', '审核教练已更新。'),
        'reviewed' => $t('Review saved.', '审核已保存。'),
        'recorded' => $t('Result recorded.', '成绩已记录。'),
        'promoted' => $t('Belt promotion confirmed.', '升带已确认。'),
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ $zh ? 'zh-CN' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
        content="width=device-width, initial-scale=1, viewport-fit=cover">

    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $t('Grading', '升带考试') }} | 1MA Digital</title>

    <style>
        * { box-sizing: border-box; }

        :root {
            color-scheme: light dark;
            --background: #f5f6f8;
            --card: #fff;
            --text: #192333;
            --muted: #657085;
            --border: #e1e5ec;
            --soft: #f4f6fa;
            --accent: #214ec8;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --background: #131720;
                --card: #1c222d;
                --text: #f3f5f8;
                --muted: #b1bbce;
                --border: #333e50;
                --soft: #252e3c;
                --accent: #365cd3;
            }
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font: 15px/1.55 -apple-system, BlinkMacSystemFont,
                "Segoe UI", sans-serif;
        }

        main {
            max-width: 920px;
            margin: auto;
            padding: 28px 20px 70px;
        }

        h1, h2, h3, p { margin: 0; }

        h1 {
            font-size: clamp(27px, 5vw, 36px);
            letter-spacing: -1px;
        }

        h2 {
            margin: 25px 0 13px;
            font-size: 20px;
        }

        h3 {
            font-size: 17px;
            overflow-wrap: anywhere;
        }

        .muted {
            color: var(--muted);
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 21px;
            margin-bottom: 15px;
        }

        .row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            align-items: center;
            flex-wrap: wrap;
        }

        .child {
            padding: 15px;
            background: var(--soft);
            border-radius: 12px;
            margin-top: 13px;
        }

        .pill {
            background: var(--soft);
            color: var(--muted);
            padding: 5px 11px;
            font-size: 12px;
            border-radius: 999px;
            font-weight: 650;
        }

        .approved, .passed {
            background: #dcfce7;
            color: #166534;
        }

        .pending {
            background: #fef3c7;
            color: #92400e;
        }

        .rejected, .failed, .absent {
            background: #fee2e2;
            color: #991b1b;
        }

        form { margin-top: 14px; }

        label {
            display: block;
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 8px;
        }

        select, textarea, input:not([type="checkbox"]) {
            display: block;
            width: 100%;
            margin-top: 6px;
            padding: 12px;
            font-size: 16px;
            border: 1px solid var(--border);
            background: var(--card);
            color: var(--text);
            border-radius: 11px;
            min-height: 46px;
        }

        button, .link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 45px;
            padding: 11px 18px;
            border-radius: 11px;
            border: 0;
            background: var(--accent);
            color: white;
            font-size: 14px;
            font-weight: 650;
            text-decoration: none;
            cursor: pointer;
        }

        .reject { background: #b42318; }
        .success { background: #167447; }

        .divider {
            height: 1px;
            background: var(--border);
            margin: 16px 0;
        }

        .notice {
            padding: 13px 16px;
            border-radius: 12px;
            margin: 16px 0;
            background: #dcfce7;
            color: #166534;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        .rank {
            font-size: 16px;
            font-weight: 650;
            margin: 9px 0;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 12px;
        }

        details { margin-top: 14px; }

        summary {
            font-weight: 650;
            cursor: pointer;
            padding: 8px 0;
        }

        .pagination {
            display: flex;
            justify-content: space-between;
            margin: 18px 0;
        }

        .pagination a {
            color: var(--text);
            padding: 10px;
        }

        @media (max-width: 600px) {
            main { padding: 20px 14px 60px; }
            .card { padding: 16px; }
            button { width: 100%; }
            .actions { flex-direction: column; }
            .child { padding: 13px; }
        }

.grading-review-stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    margin: 18px 0;
}

.grading-review-stats > div {
    padding: 16px;
    border: 1px solid rgba(128,128,128,.24);
    border-radius: 14px;
    min-width: 0;
}

.grading-review-stats span {
    font-size: 13px;
    opacity: .75;
}

.grading-review-stats strong {
    display: block;
    font-size: 26px;
    margin-top: 8px;
    font-variant-numeric: tabular-nums;
}

.grading-review-filters {
    display: grid;
    grid-template-columns: 2fr 1fr auto;
    align-items: end;
    gap: 12px;
}

.grading-review-filters label {
    display: grid;
    gap: 7px;
    min-width: 0;
    font-size: 14px;
}

.grading-review-filters input,
.grading-review-filters select {
    width: 100%;
    min-width: 0;
    min-height: 46px;
    font-size: 16px;
    box-sizing: border-box;
}

.grading-review-bottom {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 16px;
}

.grading-review-link {
    color: inherit;
    font-size: 14px;
    font-weight: 600;
    text-decoration: underline;
    text-underline-offset: 4px;
}

@media (max-width: 680px) {
    .grading-review-stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .grading-review-filters {
        grid-template-columns: minmax(0, 1fr);
    }

    .grading-review-filters button {
        width: 100%;
    }
}

</style>
</head>

<body>
<main>

    <nav class="actions"
        aria-label="{{ $t('Navigation', '页面导航') }}"
        style="margin:0 0 22px">

        @if ($role === 'parent')

            <a href="{{ route('member.dashboard') }}"
                class="link">
                ← {{ $t('Member portal', '会员中心') }}
            </a>

        @else

            <a href="{{ route('admin.dashboard') }}"
                class="link">
                ← {{ $t('Dashboard', '管理首页') }}
            </a>

        @endif

        <a href="{{ route('account.role.select') }}"
            class="link"
            style="background:var(--soft);color:var(--text)">
            {{ $t('Switch role', '切换身份') }}
        </a>

    </nav>


    <p class="muted">{{ $organization->name }}</p>

    <h1>
        {{ $role === 'parent'
            ? $t('Grading registration', '升带考试报名')
            : $t('Grading applications', '考试申请管理') }}
    </h1>

    @if ($role === 'owner' && config('grading.management_enabled'))
        <div class="actions">
            <a class="link" href="{{ route('academy.grading.index') }}">
                {{ $t('Manage examinations', '考试管理') }}
            </a>
        </div>
    @endif

    @if (session('workflow_status'))
        <div class="notice" role="status">
            {{ $messages[session('workflow_status')] ?? '' }}
        </div>
    @endif

    @if ($errors->any())
        <div class="notice error" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if ($role === 'parent')

        @include('academy.grading.inbox')

        <div class="actions">
            @if ($canPay && Route::has('academy.payer.index'))
                <a class="link"
                    href="{{ route('academy.payer.index') }}">
                    {{ $t('Payment history', '付款记录') }}
                </a>
            @endif
        </div>

        <h2>{{ $t('Open examinations', '开放报名的考试') }}</h2>

        @if ($children->isEmpty())
            <div class="card">
                {{ $t(
                    'No students are currently linked to your account.',
                    '目前没有已授权关联的学生。'
                ) }}
            </div>
        @endif

        @forelse ($events as $event)
            <article class="card">

                <h3>{{ $event->title }}</h3>

                <p class="muted">
                    {{ \Carbon\CarbonImmutable::parse(
                        $event->starts_at_utc,
                        'UTC'
                    )->setTimezone(
                        $organization->timezone
                    )->format('d M Y, h:i A') }}
                </p>

                @if ($event->venue)
                    <p class="muted">{{ $event->venue }}</p>
                @endif

                <p class="muted">
                    {{ $t('Registration closes', '报名截止') }}
                    ·
                    {{ \Carbon\CarbonImmutable::parse(
                        $event->registration_closes_at_utc,
                        'UTC'
                    )->setTimezone(
                        $organization->timezone
                    )->format('d M Y, h:i A') }}
                </p>

                @foreach ($children as $child)

                    @php
                        $matches = $rules
                            ->get($event->id, collect())
                            ->filter(
                                fn ($rule) =>
                                    $rule->from_belt_rank === $child->belt_rank
                                    && (int) $rule->from_dan === (int) $child->dan
                            );
                    @endphp

                    <div class="child">

                        <strong>{{ $child->name }}</strong>

                        <p class="muted">
                            {{ $belt($child->belt_rank) }}
                        </p>

                        @if ($registered->contains($child->id.':'.$event->id))

                            <p class="muted">
                                {{ $t('Already registered', '已报名') }}
                            </p>

                        @elseif ($matches->isEmpty())

                            <p class="muted">
                                {{ $t(
                                    'No matching grading rule.',
                                    '当前段位没有对应考试规则。'
                                ) }}
                            </p>

                        @else

                            @foreach ($matches as $rule)

                                <div class="divider"></div>

                                <div class="row">
                                    <div class="rank">
                                        {{ $belt($rule->from_belt_rank) }}
                                        →
                                        {{ $belt($rule->to_belt_rank) }}

                                        @if ($rule->to_dan)
                                            {{ $rule->to_dan }} Dan
                                        @endif
                                    </div>

                                    <strong>
                                        {{ $rule->fee_minor > 0
                                            ? 'RM '.number_format($rule->fee_minor / 100, 2)
                                            : $t('Free', '免费') }}
                                    </strong>
                                </div>

                                @if ($rule->minimum_attendance)
                                    <p class="muted">
                                        {{ $t('Attendance required', '最低出勤要求') }}
                                        · {{ $rule->minimum_attendance }}
                                        /
                                        {{ $rule->attendance_lookback_days }}
                                        {{ $t('days', '天') }}
                                    </p>
                                @endif

                                @if ($canApply)
                                    <form method="POST"
                                        action="{{ route('academy.grading.apply') }}">

                                        @csrf

                                        <input type="hidden" name="organization_id"
                                            value="{{ $organization->id }}">

                                        <input type="hidden" name="student_id"
                                            value="{{ $child->id }}">

                                        <input type="hidden" name="event_id"
                                            value="{{ $event->id }}">

                                        <input type="hidden" name="rule_id"
                                            value="{{ $rule->id }}">

                                        <button type="submit">
                                            {{ $t('Register for exam', '提交考试报名') }}
                                        </button>
                                    </form>
                                @endif

                            @endforeach

                        @endif

                    </div>

                @endforeach

            </article>
        @empty
            <div class="card">
                {{ $t(
                    'No examinations are open for registration.',
                    '目前没有开放报名的考试。'
                ) }}
            </div>
        @endforelse

        <div class="pagination">

            @if ($events->previousPageUrl())
                <a href="{{ $events->previousPageUrl() }}">
                    ← {{ $t('Previous', '上一页') }}
                </a>
            @endif

            @if ($events->nextPageUrl())
                <a href="{{ $events->nextPageUrl() }}">
                    {{ $t('Next', '下一页') }} →
                </a>
            @endif

        </div>

    @endif

    <h2>
        {{ $role === 'parent'
            ? $t('My applications', '我的报名记录')
            : $t('Applications', '考试申请') }}
    </h2>

    @if ($role !== 'parent')
        <section class="card grading-review-panel">
            @if ($selectedEvent)
                <h3>{{ $selectedEvent->title }}</h3>

                <p class="muted">
                    {{ \Carbon\CarbonImmutable::parse(
                        $selectedEvent->starts_at_utc,
                        'UTC'
                    )->setTimezone(
                        $organization->timezone
                    )->format('d M Y, h:i A') }}
                </p>

                <a href="{{ route('academy.grading.review') }}"
                    class="grading-review-link">
                    {{ $t('All examinations', '全部考试') }}
                </a>
            @endif

            <div class="grading-review-stats">
                @foreach ([
                    'all' => $t('Total', '全部'),
                    'pending' => $t('Pending', '待审核'),
                    'approved' => $t('Approved', '已批准'),
                    'rejected' => $t('Rejected', '已拒绝'),
                ] as $statusKey => $statusLabel)
                    <div>
                        <span>{{ $statusLabel }}</span>
                        <strong>
                            {{ $statusKey === 'all'
                                ? $reviewSummary->sum()
                                : ($reviewSummary[$statusKey] ?? 0) }}
                        </strong>
                    </div>
                @endforeach
            </div>

            <form method="GET"
                class="grading-review-filters"
                action="{{ route('academy.grading.review') }}">

                @if ($selectedEvent)
                    <input type="hidden"
                        name="event_id"
                        value="{{ $selectedEvent->id }}">
                @endif

                <label>
                    {{ $t('Student name', '学生姓名') }}

                    <input type="search"
                        name="student_search"
                        maxlength="100"
                        value="{{ $reviewFilters['student_search'] ?? '' }}"
                        placeholder="{{ $t('Search students', '搜索学生') }}">
                </label>

                <label>
                    {{ $t('Application status', '报名状态') }}

                    <select name="application_status">
                        <option value="">
                            {{ $t('All statuses', '全部状态') }}
                        </option>

                        @foreach ([
                            'pending' => $t('Pending', '待审核'),
                            'approved' => $t('Approved', '已批准'),
                            'rejected' => $t('Rejected', '已拒绝'),
                        ] as $key => $label)
                            <option value="{{ $key }}"
                                @selected(($reviewFilters['application_status'] ?? '') === $key)>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                </label>

                <button type="submit">
                    {{ $t('Search', '搜索') }}
                </button>
            </form>

            <div class="grading-review-bottom">
                <span class="muted">
                    {{ $applications->total() }}
                    {{ $t('applications', '份申请') }}
                </span>

                <a class="grading-review-link"
                    href="{{ route('academy.grading.review', $selectedEvent ? ['event_id' => $selectedEvent->id] : []) }}">
                    {{ $t('Clear filters', '清除筛选') }}
                </a>
            </div>
        </section>
    @endif

    @forelse ($applications as $application)

        <article class="card">

            <div class="row">
                <h3>{{ $application->student_name }}</h3>

                <span class="pill {{ $application->status }}">
                    {{ $statusLabels[$application->status] ?? $application->status }}
                </span>
            </div>

            <p class="muted">{{ $application->event_title }}</p>

            <div class="rank">
                @if ($role !== 'parent')
                    {{ $belt($application->from_belt_rank) }}
                    →
                @endif

                {{ $belt($application->to_belt_rank) }}

                @if ($application->to_dan)
                    {{ $application->to_dan }} Dan
                @endif
            </div>

            @if ($role !== 'coach')
                <p class="muted">
                    {{ $t('Examination fee', '考试费用') }}
                    · RM {{ number_format($application->fee_minor / 100, 2) }}
                </p>
            @endif

            @if ($role !== 'parent'
                && $application->attendance_count !== null)
                <p class="muted">
                    {{ $t('Attendance', '出勤次数') }}
                    · {{ $application->attendance_count }}
                </p>
            @endif

            @if ($role === 'parent'
                && $canPay
                && $application->status === 'approved')

                @include('academy.grading.payment')

            @endif

            @if ($application->result)
                <div class="actions">
                    <span class="pill {{ $application->result }}">
                        {{ $statusLabels[$application->result] ?? $application->result }}
                    </span>

                    @if ($promotions->contains($application->id))
                        <span class="pill passed">
                            {{ $t('Promoted', '已升带') }}
                        </span>
                    @endif
                </div>
            @endif

            @if ($role === 'owner'
                && $canManage
                && $application->status === 'pending')

                <details>
                    <summary>
                        {{ $t('Assign reviewer', '指派审核教练') }}
                    </summary>

                    <form method="POST"
                        action="{{ route('academy.grading.assign', $application->id) }}">

                        @csrf

                        <input type="hidden" name="organization_id"
                            value="{{ $organization->id }}">

                        <label>
                            {{ $t('Reviewer', '审核教练') }}

                            <select name="coach_profile_id">
                                <option value="">
                                    {{ $t('Owner only / Remove assignment', '仅老板审核／撤销指派') }}
                                </option>

                                @foreach ($coaches as $coach)
                                    <option value="{{ $coach->id }}"
                                        @selected(
                                            (int) $application->assigned_coach_profile_id
                                            === (int) $coach->id
                                        )>
                                        {{ $coach->name }}
                                    </option>
                                @endforeach
                            </select>
                        </label>

                        <button type="submit">
                            {{ $t('Save reviewer', '保存审核教练') }}
                        </button>

                    </form>
                </details>
            @endif

            @if ($role !== 'parent'
                && $canReview
                && $application->status === 'pending')

                <div class="divider"></div>

                <form method="POST"
                    action="{{ route('academy.grading.decision', $application->id) }}">

                    @csrf

                    <input type="hidden" name="organization_id"
                        value="{{ $organization->id }}">

                    <label>
                        {{ $t('Review remarks', '审核备注') }}

                        <textarea
                            name="reason"
                            maxlength="500"
                            rows="2"></textarea>
                    </label>

                    <p class="muted">
                        {{ $t(
                            'A reason is required when rejecting.',
                            '拒绝报名时必须填写原因。'
                        ) }}
                    </p>

                    <div class="actions">
                        <button name="decision"
                            value="approved"
                            class="success">
                            {{ $t('Approve', '批准报名') }}
                        </button>

                        <button name="decision"
                            value="rejected"
                            class="reject">
                            {{ $t('Reject', '拒绝报名') }}
                        </button>
                    </div>

                </form>
            @endif

            @if ($role !== 'parent'
                && $canRecord
                && $application->status === 'approved'
                && ! $application->result)

                <details>
                    <summary>
                        {{ $t('Record result', '录入考试成绩') }}
                    </summary>

                    <form method="POST"
                        action="{{ route('academy.grading.result', $application->id) }}">

                        @csrf

                        <input type="hidden" name="organization_id"
                            value="{{ $organization->id }}">

                        <label>
                            {{ $t('Result', '考试成绩') }}

                            <select name="result" required>
                                <option value="">
                                    {{ $t('Select result', '选择成绩') }}
                                </option>
                                <option value="passed">
                                    {{ $t('Passed', '通过') }}
                                </option>
                                <option value="failed">
                                    {{ $t('Failed', '未通过') }}
                                </option>
                                <option value="absent">
                                    {{ $t('Absent', '缺席') }}
                                </option>
                            </select>
                        </label>

                        <label>
                            {{ $t('Notes', '备注') }}
                            <textarea name="notes"
                                maxlength="1000"
                                rows="2"></textarea>
                        </label>

                        <button type="submit">
                            {{ $t('Save result', '保存成绩') }}
                        </button>

                    </form>
                </details>
            @endif

            @if ($role === 'owner'
                && $canManage
                && $application->result === 'passed'
                && ! $promotions->contains($application->id))

                <form method="POST"
                    action="{{ route('academy.grading.promote', $application->id) }}">

                    @csrf

                    <input type="hidden" name="organization_id"
                        value="{{ $organization->id }}">

                    <label>
                        <input type="checkbox"
                            name="confirm"
                            value="1"
                            required>

                        {{ $t(
                            'I confirm this belt promotion.',
                            '我确认本次正式升带。'
                        ) }}
                    </label>

                    <button type="submit" class="success">
                        {{ $t('Confirm promotion', '确认升带') }}
                    </button>
                </form>
            @endif

        </article>

    @empty

        <div class="card">
            {{ $t('No applications yet.', '暂无考试申请。') }}
        </div>

    @endforelse

    <div class="pagination">

        @if ($applications->previousPageUrl())
            <a href="{{ $applications->previousPageUrl() }}">
                ← {{ $t('Previous', '上一页') }}
            </a>
        @endif

        @if ($applications->nextPageUrl())
            <a href="{{ $applications->nextPageUrl() }}">
                {{ $t('Next', '下一页') }} →
            </a>
        @endif

    </div>

</main>
</body>
</html>
