@extends('layouts.management')

@section('title', 'Grading | 1MA Digital')

@section('content')

@php
    $zh = ($organization->locale ?? 'en') === 'zh';

    $t = static fn ($en, $cn) => $zh ? $cn : $en;

    $beltLabel = static fn ($rank) =>
        $belts[$rank][$zh ? 'zh' : 'en'] ?? $rank;

    $statuses = [
        'draft' => $t('Draft', '草稿'),
        'published' => $t('Published', '已发布'),
        'registration_closed' => $t('Registration closed', '报名已关闭'),
    ];

    $messages = [
        'created' => $t('Examination created.', '考试已创建。'),
        'rule_created' => $t('Grading rule added.', '升带规则已添加。'),
        'published' => $t('Examination published.', '考试已发布。'),
        'closed' => $t('Registration closed.', '报名已关闭。'),
    ];
@endphp

<style>
.gm {
    --gm-card: var(--surface, #fff);
    --gm-text: var(--text, #18181b);
    --gm-muted: var(--muted, #71717a);
    --gm-border: var(--border, #e4e4e7);
    --gm-soft: var(--background, #f5f5f7);
    color: var(--gm-text);
    width: 100%;
    max-width: 1160px;
    margin: 0 auto;
    padding-bottom: 48px;
}

[data-theme="dark"] .gm {
    --gm-card: var(--surface, #101012);
    --gm-text: var(--text, #fafafa);
    --gm-muted: var(--muted, #a1a1aa);
    --gm-border: var(--border, #303036);
    --gm-soft: var(--input, #18181b);
}

.gm * {
    box-sizing: border-box;
}

.gm h1,
.gm h2,
.gm h3,
.gm p {
    margin: 0;
}

.gm h1 {
    font-size: clamp(26px, 4vw, 34px);
    font-weight: 750;
    letter-spacing: -0.8px;
}

.gm h2 {
    font-size: 20px;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.gm h3 {
    font-size: 15px;
    font-weight: 650;
}

.gm-head,
.gm-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
}

.gm-muted {
    color: var(--gm-muted);
    font-size: 13px;
    line-height: 1.65;
    overflow-wrap: anywhere;
}

.gm-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin: 24px 0;
}

.gm-stat,
.gm-card {
    background: var(--gm-card);
    border: 1px solid var(--gm-border);
    border-radius: 18px;
    padding: 22px;
    min-width: 0;
}

.gm-stat strong {
    display: block;
    font-size: 30px;
    font-weight: 750;
    margin-top: 8px;
    font-variant-numeric: tabular-nums;
}

.gm-card {
    margin-bottom: 16px;
}

.gm-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
    margin-top: 18px;
}

.gm label {
    display: flex;
    flex-direction: column;
    gap: 7px;
    font-size: 13px;
    font-weight: 600;
    min-width: 0;
}

.gm input,
.gm select,
.gm textarea {
    box-sizing: border-box;
    display: block;
    width: 100%;
    min-width: 0;
    min-height: 46px;
    background: var(--gm-card);
    color: var(--gm-text);
    border: 1px solid var(--gm-border);
    border-radius: 11px;
    padding: 11px 13px;
    font: inherit;
    font-size: 16px;
    font-weight: 400;
}

.gm input:focus,
.gm select:focus,
.gm textarea:focus {
    outline: 2px solid var(--brand, #315bd4);
    outline-offset: 2px;
}

.gm button,
.gm summary {
    cursor: pointer;
    font-size: 14px;
    font-weight: 600;
}

.gm button {
    border: 0;
    padding: 12px 18px;
    border-radius: 11px;
    min-height: 44px;
    color: white;
    background: var(--brand, #315bd4);
}

.gm button:hover {
    background: var(--brand-hover, #2649ad);
}

.gm button:disabled {
    opacity: .45;
    cursor: not-allowed;
}

.gm summary {
    padding: 6px 0;
    color: var(--gm-text);
}

.gm-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 18px;
}

.gm-divider {
    border-top: 1px solid var(--gm-border);
    margin: 18px 0;
}

.gm-pill {
    display: inline-flex;
    padding: 6px 11px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 650;
    background: var(--gm-soft);
    color: var(--gm-muted);
}

.gm-pill.published {
    background: #dcfce7;
    color: #166534;
}

.gm-pill.registration_closed {
    background: #ffedd5;
    color: #9a3412;
}

.gm-rule {
    background: var(--gm-soft);
    padding: 14px;
    margin-top: 10px;
    border-radius: 12px;
}

.gm-notice {
    border-radius: 12px;
    background: #dcfce7;
    color: #166534;
    padding: 14px;
    margin-bottom: 16px;
}

.gm-error {
    background: #fee2e2;
    color: #991b1b;
}

.gm-wide {
    grid-column: 1 / -1;
}

.gm-empty {
    text-align: center;
    padding: 45px 20px;
}

.gm-danger {
    background: #b42318 !important;
}

@media (max-width: 640px) {
    .gm-grid {
        grid-template-columns: minmax(0, 1fr);
        gap: 13px;
    }

    .gm-card {
        padding: 17px;
        border-radius: 15px;
    }

    .gm-stats {
        gap: 8px;
        margin: 18px 0;
    }

    .gm-stat {
        padding: 12px 10px;
        border-radius: 13px;
    }

    .gm-stat strong {
        font-size: 24px;
    }

    .gm-stat .gm-muted {
        font-size: 11px;
    }

    .gm-actions form,
    .gm-actions button {
        width: 100%;
    }
}

.gm-schedule-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    padding-top: 16px;
    margin-top: 4px;
    border-top: 1px solid var(--gm-border);
}

.gm-schedule-heading strong {
    font-size: 15px;
    font-weight: 650;
}

.gm input[type="date"],
.gm input[type="time"] {
    min-width: 0;
    max-width: 100%;
    width: 100%;
    min-height: 48px;
    background: var(--input, var(--gm-card));
    color: var(--gm-text);
}

.gm input[type="date"]::-webkit-date-and-time-value,
.gm input[type="time"]::-webkit-date-and-time-value {
    text-align: left;
}

@media (max-width: 640px) {
    .gm-schedule-heading {
        align-items: flex-start;
        flex-direction: column;
    }

    .gm input[type="date"],
    .gm input[type="time"] {
        font-size: 16px;
    }
}


.gm-filter-grid {
    display: grid;
    grid-template-columns: 2fr 1fr 1fr;
    gap: 14px;
    align-items: end;
}

.gm-filter-actions {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 16px;
}

.gm-filter-buttons {
    display: flex;
    align-items: center;
    gap: 14px;
}

.gm-filter-reset {
    color: var(--gm-muted);
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;
    padding: 12px 4px;
}

.gm-filter-reset:hover {
    color: var(--gm-text);
}

@media (max-width: 760px) {
    .gm-filter-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .gm-filter-grid label:first-child {
        grid-column: 1 / -1;
    }
}

@media (max-width: 420px) {
    .gm-filter-grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .gm-filter-buttons {
        width: 100%;
        justify-content: flex-end;
    }
}

</style>

<div class="gm">

    <div class="gm-head">
        <div>
            <h1>{{ $t('Grading', '升带考试') }}</h1>

            <p class="gm-muted">
                {{ $organization->name }}
                ·
                {{ $timezone }}
            </p>
        </div>
    </div>

    @if ($role === 'owner'
        && config('grading.workflow_enabled'))

        <div class="gm-actions">
            <a href="{{ route('academy.grading.review') }}"
                style="display:inline-flex;align-items:center;
                min-height:44px;padding:11px 18px;
                border-radius:11px;text-decoration:none;
                color:white;background:var(--brand,#315bd4);
                font-size:14px;font-weight:600;">

                {{ $t('Review applications', '审核考试申请') }}

            </a>
        </div>

    @endif

    <div class="gm-stats">
        @foreach ($statuses as $key => $label)
            <div class="gm-stat">
                <div class="gm-muted">{{ $label }}</div>
                <strong>{{ $summary[$key] ?? 0 }}</strong>
            </div>
        @endforeach
    </div>

    @if (session('grading_status'))
        <div class="gm-notice" role="status">
            {{ $messages[session('grading_status')] ?? '' }}
        </div>
    @endif

    @if ($errors->any())
        <div class="gm-notice gm-error" role="alert">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    @if ($canManage)
        <details class="gm-card"
            @if ($errors->has('title') || old('title')) open @endif>

            <summary>
                ＋ {{ $t('Create examination', '创建考试') }}
            </summary>

            <form method="POST"
                action="{{ route('academy.grading.events.store') }}">

                @csrf

                <input type="hidden"
                    name="organization_id"
                    value="{{ $organization->id }}">

                <div class="gm-grid">

                    <label>
                        {{ $t('Examination title', '考试名称') }}
                        <input name="title"
                            maxlength="255"
                            value="{{ old('title') }}"
                            required>
                    </label>

                    <label>
                        {{ $t('Venue', '考试地点') }}
                        <input name="venue"
                            maxlength="255"
                            value="{{ old('venue') }}">
                    </label>

                    <div class="gm-wide gm-schedule-heading">
                        <strong>
                            {{ $t('Examination schedule', '考试安排') }}
                        </strong>

                        <span class="gm-muted">
                            {{ $t('Local time', '当地时间') }}
                            · {{ $timezone }}
                        </span>
                    </div>

                    <label>
                        {{ $t('Examination date', '考试日期') }}

                        <input type="date"
                            name="examination_date"
                            value="{{ old('examination_date') }}"
                            required>
                    </label>

                    <label>
                        {{ $t('Examination time', '考试时间') }}

                        <input type="time"
                            name="examination_time"
                            step="60"
                            value="{{ old('examination_time') }}"
                            required>
                    </label>

                    <div class="gm-wide gm-schedule-heading">
                        <strong>
                            {{ $t('Registration deadline', '报名截止') }}
                        </strong>
                    </div>

                    <label>
                        {{ $t('Closing date', '截止日期') }}

                        <input type="date"
                            name="registration_deadline_date"
                            value="{{ old('registration_deadline_date') }}"
                            required>
                    </label>

                    <label>
                        {{ $t('Closing time', '截止时间') }}

                        <input type="time"
                            name="registration_deadline_time"
                            step="60"
                            value="{{ old('registration_deadline_time') }}"
                            required>
                    </label>

                    <label class="gm-wide">
                        {{ $t('Description', '考试说明') }}
                        <textarea name="description"
                            rows="3"
                            maxlength="5000">{{ old('description') }}</textarea>
                    </label>

                </div>

                <div class="gm-actions">
                    <button type="submit">
                        {{ $t('Save draft', '保存草稿') }}
                    </button>
                </div>
            </form>
        </details>
    @endif

    <div class="gm-card">
        <form method="GET"
            class="gm-filter-form"
            action="{{ route('academy.grading.index') }}">

            <div class="gm-filter-grid">
                <label>
                    {{ $t('Search examinations', '搜索考试') }}

                    <input type="search"
                        name="search"
                        maxlength="100"
                        placeholder="{{ $t('Examination title', '考试名称') }}"
                        value="{{ $gradingFilters['search'] ?? '' }}">
                </label>

                <label>
                    {{ $t('Examination date', '考试日期') }}

                    <input type="date"
                        name="exam_date"
                        value="{{ $gradingFilters['exam_date'] ?? '' }}">
                </label>

                <label>
                    {{ $t('Status', '考试状态') }}

                    <select name="exam_status">
                        <option value="">
                            {{ $t('All statuses', '全部状态') }}
                        </option>

                        @foreach ($statuses as $key => $label)
                            <option value="{{ $key }}"
                                @selected(($gradingFilters['exam_status'] ?? '') === $key)>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                </label>
            </div>

            <div class="gm-filter-actions">
                <span class="gm-muted">
                    {{ $events->total() }}
                    {{ $t('examinations', '场考试') }}
                </span>

                <div class="gm-filter-buttons">
                    @if (array_filter($gradingFilters, fn ($value) => $value !== null && $value !== ''))
                        <a href="{{ route('academy.grading.index') }}"
                            class="gm-filter-reset">
                            {{ $t('Clear filters', '清除筛选') }}
                        </a>
                    @endif

                    <button type="submit">
                        {{ $t('Search', '搜索') }}
                    </button>
                </div>
            </div>
        </form>
    </div>

    @forelse ($events as $event)

        @php
            $eventRules = $rules->get($event->id, collect());

            $starts = \Carbon\CarbonImmutable::parse(
                $event->getRawOriginal('starts_at_utc'),
                'UTC'
            )->setTimezone($timezone);

            $deadline = \Carbon\CarbonImmutable::parse(
                $event->getRawOriginal('registration_closes_at_utc'),
                'UTC'
            )->setTimezone($timezone);
        @endphp

        <article class="gm-card">

            <div class="gm-row">
                <h2>{{ $event->title }}</h2>

                <span class="gm-pill {{ $event->status }}">
                    {{ $statuses[$event->status] ?? $event->status }}
                </span>
            </div>

            <div style="margin-top: 12px">
                <p class="gm-muted">
                    {{ $t('Examination', '考试时间') }}
                    · {{ $starts->format('d M Y, h:i A') }}
                </p>

                <p class="gm-muted">
                    {{ $t('Registration deadline', '报名截止') }}
                    · {{ $deadline->format('d M Y, h:i A') }}
                </p>

                @if ($event->venue)
                    <p class="gm-muted">
                        {{ $t('Venue', '地点') }}
                        · {{ $event->venue }}
                    </p>
                @endif

                @if ($event->description)
                    <p class="gm-muted" style="margin-top: 8px">
                        {{ $event->description }}
                    </p>
                @endif
            </div>

            <div class="gm-divider"></div>

            @if ($role === 'owner' && config('grading.workflow_enabled'))
                <div class="gm-actions gm-event-applications"
                    style="margin-bottom:18px">
                    <a href="{{ route('academy.grading.review', ['event_id' => $event->id]) }}"
                        style="display:inline-flex;align-items:center;
                        justify-content:center;min-height:44px;
                        padding:11px 16px;border-radius:11px;
                        border:1px solid var(--gm-border);
                        color:var(--gm-text);text-decoration:none;
                        font-weight:600;font-size:14px">
                        {{ $t('View applications', '查看报名名单') }}
                    </a>
                </div>
            @endif

            <h3>
                {{ $t('Grading rules', '升带规则') }}
                ({{ $eventRules->count() }})
            </h3>

            @forelse ($eventRules as $rule)
                <div class="gm-rule">
                    <div class="gm-row">
                        <strong>
                            {{ $beltLabel($rule->from_belt_rank) }}

                            @if ($rule->from_dan)
                                {{ $rule->from_dan }} Dan
                            @endif

                            →

                            {{ $beltLabel($rule->to_belt_rank) }}

                            @if ($rule->to_dan)
                                {{ $rule->to_dan }} Dan
                            @endif
                        </strong>

                        @if ($role === 'owner')
                            <strong>
                                {{ $rule->currency }}
                                {{ number_format($rule->fee_minor / 100, 2) }}
                            </strong>
                        @endif
                    </div>

                    @if ($rule->minimum_attendance)
                        <p class="gm-muted">
                            {{ $t('Minimum attendance', '最低出勤次数') }}
                            · {{ $rule->minimum_attendance }}
                            /
                            {{ $rule->attendance_lookback_days }}
                            {{ $t('days', '天') }}
                        </p>
                    @else
                        <p class="gm-muted">
                            {{ $t('No minimum attendance', '无最低出勤限制') }}
                        </p>
                    @endif
                </div>
            @empty
                <p class="gm-muted" style="margin-top: 10px">
                    {{ $t('No grading rules yet.', '尚未设置升带规则。') }}
                </p>
            @endforelse

            @if ($role === 'owner'
                && $canManage
                && $event->status === 'draft')

                <div class="gm-divider"></div>

                <details>
                    <summary>
                        ＋ {{ $t('Add grading rule', '添加升带规则') }}
                    </summary>

                    <form method="POST"
                        action="{{ route('academy.grading.rules.store', $event->id) }}">

                        @csrf

                        <input type="hidden"
                            name="organization_id"
                            value="{{ $organization->id }}">

                        <div class="gm-grid">

                            <label>
                                {{ $t('Current belt', '当前段位') }}

                                <select name="from_belt_rank" required>
                                    @foreach ($belts as $key => $label)
                                        <option value="{{ $key }}">
                                            {{ $beltLabel($key) }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>

                            <label>
                                {{ $t('Target belt', '目标段位') }}

                                <select name="to_belt_rank" required>
                                    <option value="">
                                        {{ $t('Select belt', '选择段位') }}
                                    </option>

                                    @foreach ($belts as $key => $label)
                                        <option value="{{ $key }}">
                                            {{ $beltLabel($key) }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>

                            <label>
                                {{ $t('Current Dan', '当前黑带段数') }}
                                <input type="number"
                                    name="from_dan"
                                    min="0"
                                    max="10"
                                    value="0"
                                    required>
                            </label>

                            <label>
                                {{ $t('Target Dan', '目标黑带段数') }}
                                <input type="number"
                                    name="to_dan"
                                    min="0"
                                    max="10"
                                    value="0"
                                    required>
                            </label>

                            <label>
                                {{ $t('Minimum attendance', '最低出勤次数') }}
                                <input type="number"
                                    name="minimum_attendance"
                                    min="0">
                            </label>

                            <label>
                                {{ $t('Attendance lookback days', '出勤统计天数') }}
                                <input type="number"
                                    name="attendance_lookback_days"
                                    min="1">
                            </label>

                            <label>
                                {{ $t('Examination fee (RM)', '考试费用（RM）') }}
                                <input type="number"
                                    name="fee"
                                    min="0"
                                    max="999999.99"
                                    step="0.01"
                                    value="0.00"
                                    required>
                            </label>

                        </div>

                        <div class="gm-actions">
                            <button type="submit">
                                {{ $t('Save rule', '保存规则') }}
                            </button>
                        </div>

                    </form>
                </details>
            @endif

            @if ($canManage && $event->status === 'draft')
                <div class="gm-actions">
                    <form method="POST"
                        action="{{ route('academy.grading.events.publish', $event->id) }}">

                        @csrf

                        <input type="hidden"
                            name="organization_id"
                            value="{{ $organization->id }}">

                        <button type="submit"
                            @disabled($eventRules->isEmpty())>
                            {{ $t('Publish examination', '发布考试') }}
                        </button>
                    </form>
                </div>
            @endif

            @if ($canManage && $event->status === 'published')
                <div class="gm-actions">
                    <form method="POST"
                        action="{{ route('academy.grading.events.close', $event->id) }}">

                        @csrf

                        <input type="hidden"
                            name="organization_id"
                            value="{{ $organization->id }}">

                        <button type="submit" class="gm-danger">
                            {{ $t('Close registration', '关闭报名') }}
                        </button>
                    </form>
                </div>
            @endif

        </article>

    @empty
        <div class="gm-card gm-empty">
            <h2>
                @if (array_filter($gradingFilters, fn ($value) => $value !== null && $value !== ''))
                    {{ $t('No matching examinations', '没有符合条件的考试') }}
                @else
                    {{ $t('No examinations yet', '暂无考试') }}
                @endif
            </h2>

            <p class="gm-muted" style="margin-top: 8px">
                @if (array_filter($gradingFilters, fn ($value) => $value !== null && $value !== ''))
                    {{ $t('Try another date or search term.', '请尝试其他日期或关键词。') }}
                @elseif ($canManage)
                    {{ $t('Create an examination to get started.', '创建第一场升带考试。') }}
                @endif
            </p>
        </div>
    @endforelse

    {{ $events->links() }}

</div>
@endsection
