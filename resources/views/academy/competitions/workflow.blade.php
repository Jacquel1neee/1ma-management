@php
    $zh = ($organization->locale ?? 'en') === 'zh';
    $lang = $zh ? 'zh' : 'en';
    $t = static fn ($en, $cn) => $zh ? $cn : $en;

    $parent = $role === 'parent';
    $owner = $role === 'owner';

    $disciplines = config('competitions.disciplines', []);
    $resultTypes = config('competitions.results', []);
    $belts = config('academy.belts', []);

    $statuses = [
        'pending' => $t('Pending review', '等待审核'),
        'approved' => $t('Approved', '已批准'),
        'rejected' => $t('Rejected', '已拒绝'),
    ];

    $messages = [
        'submitted' => $t('Registration submitted for review.', '报名已提交，等待审核。'),
        'assigned' => $t('Coach assignment updated.', '负责教练已更新。'),
        'reviewed' => $t('Registration reviewed.', '报名审核已完成。'),
        'recorded' => $t('Competition result recorded.', '比赛成绩已记录。'),
    ];

    $money = static fn ($minor) =>
        'RM '.number_format($minor / 100, 2);

    $belt = static fn ($key) =>
        $belts[$key][$lang] ?? $key;

    $date = static fn ($value, $timezone) =>
        \Carbon\CarbonImmutable::parse($value, 'UTC')
            ->setTimezone($timezone)
            ->format('d M Y · H:i');

    $weight = static fn ($grams) =>
        rtrim(rtrim(number_format($grams / 1000, 3, '.', ''), '0'), '.').' kg';
@endphp

<!DOCTYPE html>
<html lang="{{ $zh ? 'zh-CN' : 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">

    <title>{{ $t('Competitions', '比赛') }} | 1MA Digital</title>

    <style>
        :root {
            color-scheme:light dark;
            --bg:#f5f5f7;
            --card:#fff;
            --text:#18181b;
            --muted:#71717a;
            --line:#e4e4e7;
            --accent:#dc2626;
            --soft:#f4f4f5;
        }
        @media(prefers-color-scheme:dark) {
            :root {
                --bg:#101012;
                --card:#191a22;
                --text:#fafafa;
                --muted:#a1a1aa;
                --line:#34343c;
                --soft:#24252e;
            }
        }
        * {box-sizing:border-box}
        body {
            margin:0;
            background:var(--bg);
            color:var(--text);
            font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
            line-height:1.5;
        }
        main {max-width:1050px;margin:auto;padding:28px 22px 80px}
        h1,h2,h3,p {margin:0}
        h1 {font-size:30px;letter-spacing:-.8px}
        h2 {font-size:21px}
        h3 {font-size:17px}
        h1,h2,h3,p {overflow-wrap:anywhere}
        .muted {color:var(--muted);font-size:13px}
        .brand {font-size:14px;font-weight:750}
        .row {
            display:flex;
            gap:12px;
            align-items:center;
            justify-content:space-between;
            flex-wrap:wrap;
        }
        .section {margin:28px 0 14px}
        .card {
            border:1px solid var(--line);
            background:var(--card);
            border-radius:18px;
            padding:22px;
            margin:0 0 16px;
        }
        .sub {
            padding:16px 0;
            margin-top:12px;
            border-top:1px solid var(--line);
        }
        .sub:last-child {padding-bottom:0}
        .grid {
            display:grid;
            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:14px;
        }
        .date {
            background:var(--soft);
            border-radius:12px;
            padding:14px;
            margin-top:15px;
        }
        .date strong {display:block;margin-top:5px;font-size:14px}
        .field {
            display:flex;
            flex-direction:column;
            gap:7px;
            font-size:13px;
            font-weight:600;
            min-width:0;
        }
        input,select,textarea {
            width:100%;
            min-width:0;
            border:1px solid var(--line);
            background:var(--soft);
            color:var(--text);
            padding:12px;
            font:inherit;
            border-radius:10px;
            min-height:45px;
        }
        input:focus,select:focus,textarea:focus {
            outline:2px solid rgba(220,38,38,.3);
            border-color:var(--accent);
        }
        .btn {
            display:inline-flex;
            align-items:center;
            justify-content:center;
            background:var(--accent);
            color:#fff;
            border:1px solid transparent;
            border-radius:11px;
            font:inherit;
            font-size:14px;
            font-weight:700;
            text-decoration:none;
            padding:12px 18px;
            cursor:pointer;
            min-height:44px;
        }
        .secondary {
            background:var(--card);
            border-color:var(--line);
            color:var(--text);
        }
        .actions {
            display:flex;
            gap:10px;
            flex-wrap:wrap;
            align-items:end;
            margin-top:15px;
        }
        .actions .field {flex:1;min-width:140px}
        .tag {
            border:1px solid var(--line);
            padding:6px 12px;
            border-radius:40px;
            font-size:12px;
            font-weight:650;
        }
        .pending {background:rgba(245,158,11,.12)}
        .approved {background:rgba(34,197,94,.12)}
        .rejected {background:rgba(239,68,68,.12)}
        .notice {
            border:1px solid #22c55e;
            padding:16px;
            border-radius:12px;
            margin:16px 0;
        }
        .error {border-color:#ef4444}
        .result {
            padding:16px;
            margin-top:15px;
            border-radius:12px;
            background:var(--soft);
            font-weight:750;
        }
        .gold {border-left:5px solid #eab308}
        .silver {border-left:5px solid #94a3b8}
        .bronze {border-left:5px solid #b56832}
        .empty {text-align:center;padding:32px 12px}
        .description {white-space:pre-line;margin-top:12px}
        summary {cursor:pointer;font-weight:700}
        details[open] summary {margin-bottom:15px}
        nav svg {width:20px;height:20px}
        nav a {color:inherit}
        @media(max-width:650px) {
            main {padding:18px 14px 60px}
            .grid {grid-template-columns:1fr}
            .card {padding:16px}
            .actions .field {min-width:100%}
            .actions .btn {width:100%}
            h1 {font-size:25px}
            input,select,textarea {font-size:16px}
        }
    </style>
</head>

<body>
<main>

    <header class="row">
        <div>
            <div class="brand">{{ $organization->name }}</div>
            <div class="muted">1MA Digital · {{ $organization->timezone }}</div>
        </div>

        @if ($parent)
            <a class="btn secondary" href="{{ route('member.dashboard') }}">
                {{ $t('Dashboard', '首页') }}
            </a>
        @elseif ($owner && config('competitions.management_enabled'))
            <a class="btn secondary" href="{{ route('academy.competitions.index') }}">
                {{ $t('Competition management', '比赛管理') }}
            </a>
        @else
            <a class="btn secondary" href="{{ route('admin.dashboard') }}">
                {{ $t('Dashboard', '首页') }}
            </a>
        @endif

        @if ($parent)
            <a class="btn secondary"
               href="{{ route('academy.competitions.payments.index') }}">
                {{ $t('Payments & notifications', '付款与通知') }}
            </a>
        @endif

        @if (
            ($parent || $owner)
            && config('competitions.results_enabled', false)
            && app(\App\Services\OrganizationAuthorization::class)->allows(
                auth()->user(),
                request()->session(),
                'competitions.view'
            )
        )
            <a class="btn secondary"
               href="{{ route('academy.competitions.history') }}">
                {{ $t('Medals & history', '奖牌与历史') }}
            </a>
        @endif
    </header>

    @if (
        config('competitions.teams_enabled', false)
        && ($parent || $owner)
    )
        <div class="actions">
            <a class="btn secondary"
               href="{{ $parent
                    ? route('academy.competitions.teams.parent')
                    : route('academy.competitions.teams.index') }}">
                {{ $parent
                    ? $t('Team invitations', '团队邀请')
                    : $t('Team competitions', '团体比赛') }}
            </a>
        </div>
    @endif

    <div class="section">
        <h1>
            {{ $parent
                ? $t('Competitions', '比赛报名')
                : $t('Competition review', '比赛报名审核') }}
        </h1>
    </div>

    @if (session('competition_workflow'))
        <div class="notice" role="status">
            {{ $messages[session('competition_workflow')] ?? '' }}
        </div>
    @endif

    @if ($errors->any())
        <div class="notice error" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if ($parent)

        @if ($children->isEmpty())
            <div class="card empty">
                {{ $t('No linked active students.', '暂无已关联的在读学员。') }}
            </div>
        @endif

        <h2 class="section">
            {{ $t('Open for registration', '开放报名的比赛') }}
        </h2>

        @forelse ($events as $event)

            <article class="card">

                <h2>{{ $event->title }}</h2>

                <p class="muted">
                    {{ $event->organizer }}
                    @if ($event->venue)
                        · {{ $event->venue }}
                    @endif
                </p>

                <div class="grid">
                    <div class="date">
                        <span class="muted">
                            {{ $t('Competition date', '比赛日期') }}
                        </span>
                        <strong>
                            {{ $date($event->starts_at_utc, $event->timezone) }}
                        </strong>
                    </div>

                    <div class="date">
                        <span class="muted">
                            {{ $t('Registration closes', '报名截止') }}
                        </span>
                        <strong>
                            {{ $date($event->registration_closes_at_utc, $event->timezone) }}
                        </strong>
                    </div>
                </div>

                @if ($event->description)
                    <p class="description muted">{{ $event->description }}</p>
                @endif

                @foreach ($divisions->get($event->id, collect()) as $division)

                    @php
                        $needsWeight =
                            $division->minimum_weight_g !== null
                            || $division->maximum_weight_g !== null;
                    @endphp

                    <div class="sub">

                        <div class="row">
                            <div>
                                <p class="muted">
                                    {{ $disciplines[$division->discipline][$lang] ?? $division->discipline }}
                                </p>

                                <h3>{{ $division->name }}</h3>
                            </div>

                            <strong>
                                {{ $division->fee_minor > 0
                                    ? $money($division->fee_minor)
                                    : $t('Free', '免费') }}
                            </strong>
                        </div>

                        <div class="muted" style="margin-top:8px">

                            @if ($division->gender)
                                {{ $division->gender === 'male'
                                    ? $t('Male', '男子')
                                    : $t('Female', '女子') }}
                            @endif

                            @if ($division->minimum_age !== null)
                                · {{ $t('Min age', '最低年龄') }}
                                {{ $division->minimum_age }}
                            @endif

                            @if ($division->maximum_age !== null)
                                · {{ $t('Max age', '最高年龄') }}
                                {{ $division->maximum_age }}
                            @endif

                            @if ($division->minimum_belt)
                                · {{ $t('Min belt', '最低腰带') }}
                                {{ $belt($division->minimum_belt) }}
                            @endif

                            @if ($division->maximum_belt)
                                · {{ $t('Max belt', '最高腰带') }}
                                {{ $belt($division->maximum_belt) }}
                            @endif

                            @if ($division->minimum_weight_g !== null)
                                · ≥ {{ $weight($division->minimum_weight_g) }}
                            @endif

                            @if ($division->maximum_weight_g !== null)
                                · ≤ {{ $weight($division->maximum_weight_g) }}
                            @endif

                        </div>

                        @if ($canApply && $children->isNotEmpty())

                            <form method="POST"
                                  class="actions"
                                  action="{{ route('academy.competitions.apply') }}">

                                @csrf

                                <input type="hidden"
                                       name="organization_id"
                                       value="{{ $organization->id }}">

                                <input type="hidden"
                                       name="competition_id"
                                       value="{{ $event->id }}">

                                <input type="hidden"
                                       name="division_id"
                                       value="{{ $division->id }}">

                                <label class="field">
                                    {{ $t('Student', '参赛学员') }}

                                    <select name="student_id" required>
                                        <option value="">
                                            {{ $t('Select student', '选择学员') }}
                                        </option>

                                        @foreach ($children as $child)
                                            <option value="{{ $child->id }}">
                                                {{ $child->name }}
                                                · {{ $belt($child->belt_rank) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </label>

                                @if ($needsWeight)
                                    <label class="field">
                                        {{ $t('Current weight', '目前体重') }} (kg)

                                        <input name="weight_kg"
                                               type="number"
                                               inputmode="decimal"
                                               step="0.001"
                                               min="0.001"
                                               max="1000"
                                               required>
                                    </label>
                                @endif

                                <button class="btn" type="submit">
                                    {{ $t('Register', '提交报名') }}
                                </button>
                            </form>

                        @endif

                    </div>

                @endforeach

            </article>

        @empty

            <div class="card empty">
                {{ $t('No competitions are open for registration.', '目前没有开放报名的比赛。') }}
            </div>

        @endforelse

        @if ($events->hasPages())
            {{ $events->appends(request()->only('registrations'))->links() }}
        @endif

    @else

        <form class="card"
              method="GET"
              action="{{ route('academy.competitions.review') }}">

            <div class="grid">
                <label class="field">
                    {{ $t('Search', '搜索') }}

                    <input name="search"
                           maxlength="100"
                           value="{{ $filters['search'] ?? '' }}"
                           placeholder="{{ $t('Student or competition', '学员或比赛名称') }}">
                </label>

                <label class="field">
                    {{ $t('Registration status', '报名状态') }}

                    <select name="status">

                        <option value="">
                            {{ $t('All statuses', '所有状态') }}
                        </option>

                        @foreach ($statuses as $key => $label)
                            <option value="{{ $key }}"
                                    @selected(($filters['status'] ?? '') === $key)>
                                {{ $label }}
                            </option>
                        @endforeach

                    </select>
                </label>
            </div>

            <div class="actions">

                <button class="btn" type="submit">
                    {{ $t('Search', '搜索') }}
                </button>

                <a class="btn secondary"
                   href="{{ route('academy.competitions.review') }}">
                    {{ $t('Reset', '重置') }}
                </a>

            </div>
        </form>

    @endif

    <h2 class="section">
        {{ $parent
            ? $t('My registrations', '我的比赛报名')
            : $t('Registrations', '报名记录') }}

        ({{ $entries->total() }})
    </h2>

    @forelse ($entries as $entry)

        @php
            $recorded = $results->get($entry->id);

            $started = \Carbon\CarbonImmutable::parse(
                $entry->starts_at_utc,
                'UTC'
            )->lessThanOrEqualTo(now('UTC'));
        @endphp

        <article class="card">

            <div class="row">

                <div>
                    <h2>{{ $entry->student_name }}</h2>
                    <p class="muted">
                        {{ $entry->competition_title }}
                    </p>
                </div>

                <span class="tag {{ $entry->status }}">
                    {{ $statuses[$entry->status] ?? $entry->status }}
                </span>

            </div>

            <div class="sub">

                <h3>{{ $entry->division_name }}</h3>

                <p class="muted">

                    {{ $disciplines[$entry->discipline][$lang] ?? $entry->discipline }}

                    · {{ $belt($entry->belt_rank) }}

                    @if ($entry->weight_g !== null)
                        · {{ $weight($entry->weight_g) }}
                    @endif

                    @if ($role !== 'coach')
                        · {{ $entry->fee_minor > 0
                            ? $money($entry->fee_minor)
                            : $t('Free', '免费') }}
                    @endif

                </p>

                <p class="muted">
                    {{ $date($entry->starts_at_utc, $entry->timezone) }}
                </p>

            </div>

            @if ($entry->status === 'rejected' && $entry->review_reason)
                <div class="notice error">
                    <strong>{{ $t('Reason', '拒绝原因') }}</strong>
                    <p>{{ $entry->review_reason }}</p>
                </div>
            @endif

            @if ($canAssign && $entry->status === 'pending')

                <form method="POST"
                      class="actions"
                      action="{{ route('academy.competitions.assign', $entry->id) }}">

                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $organization->id }}">

                    <label class="field">
                        {{ $t('Assigned coach', '负责教练') }}

                        <select name="coach_profile_id">

                            <option value="">
                                {{ $t('Unassigned', '未分配') }}
                            </option>

                            @foreach ($coaches as $coach)
                                <option value="{{ $coach->id }}"
                                        @selected((int) $entry->assigned_coach_profile_id === (int) $coach->id)>
                                    {{ $coach->name }}
                                </option>
                            @endforeach

                        </select>
                    </label>

                    <button type="submit" class="btn secondary">
                        {{ $t('Update coach', '更新教练') }}
                    </button>
                </form>

            @endif

            @if ($canReview && $entry->status === 'pending')

                <div class="sub">

                    <form method="POST"
                          action="{{ route('academy.competitions.decision', $entry->id) }}">

                        @csrf

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $organization->id }}">

                        <input type="hidden"
                               name="decision"
                               value="approved">

                        <button class="btn" type="submit">
                            {{ $t('Approve registration', '批准报名') }}
                        </button>

                    </form>

                    <details style="margin-top:16px">

                        <summary>
                            {{ $t('Reject registration', '拒绝报名') }}
                        </summary>

                        <form method="POST"
                              action="{{ route('academy.competitions.decision', $entry->id) }}">

                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $organization->id }}">

                            <input type="hidden"
                                   name="decision"
                                   value="rejected">

                            <label class="field">
                                {{ $t('Reason for rejection', '拒绝原因') }}

                                <textarea name="reason"
                                          rows="3"
                                          maxlength="1000"
                                          required></textarea>
                            </label>

                            <div class="actions">
                                <button type="submit" class="btn secondary">
                                    {{ $t('Confirm rejection', '确认拒绝') }}
                                </button>
                            </div>

                        </form>

                    </details>

                </div>

            @endif

            @if ($recorded)

                <div class="result {{ $recorded }}">

                    {{ $t('Result', '比赛成绩') }} ·

                    {{ $resultTypes[$recorded][$lang] ?? $recorded }}

                </div>

            @elseif ($canResult && $entry->status === 'approved' && $started)

                <form method="POST"
                      class="actions"
                      data-confirm-result
                      action="{{ route('academy.competitions.result', $entry->id) }}">

                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $organization->id }}">

                    <label class="field">

                        {{ $t('Competition result', '比赛成绩') }}

                        <select name="result" required>

                            <option value="">
                                {{ $t('Select result', '选择成绩') }}
                            </option>

                            @foreach ($resultTypes as $key => $label)

                                <option value="{{ $key }}">
                                    {{ $label[$lang] }}
                                </option>

                            @endforeach
                        </select>

                    </label>

                    <button class="btn" type="submit">
                        {{ $t('Record result', '记录成绩') }}
                    </button>

                </form>

            @endif

        </article>

    @empty

        <div class="card empty">
            {{ $t('No registrations found.', '暂无报名记录。') }}
        </div>

    @endforelse

    @if ($entries->hasPages())
        {{ $entries->appends(request()->only('events'))->links() }}
    @endif

</main>

<script>
document.querySelectorAll('[data-confirm-result]').forEach(form => {
    form.addEventListener('submit', event => {
        const message = @json($zh
            ? '确认记录比赛成绩？请先检查学员及奖项。'
            : 'Record this result? Please verify the student and award.');

        if (!window.confirm(message)) {
            event.preventDefault();
        }
    });
});
</script>

</body>
</html>
