@php
    $zh = ($organization->locale ?? 'en') === 'zh';
    $lang = $zh ? 'zh' : 'en';
    $t = static fn ($en, $cn) => $zh ? $cn : $en;
    $parent = $role === 'parent';

    $disciplines = config('competitions.disciplines', []);
    $modes = config('competitions.team_fee_modes', []);
    $resultTypes = config('competitions.results', []);

    $money = static fn ($minor) =>
        'RM '.number_format(((int) $minor) / 100, 2);

    $date = static fn ($value, $zone) =>
        \Carbon\CarbonImmutable::parse($value, 'UTC')
            ->setTimezone($zone)
            ->format('d M Y · H:i');

    $messages = [
        'created' => $t('Team created.', '队伍已创建。'),
        'invited' => $t('Invitation sent.', '邀请已发送。'),
        'removed' => $t('Member removed.', '队员已移除。'),
        'responded' => $t('Response saved.', '回复已保存。'),
        'locked' => $t('Roster locked.', '参赛名单已锁定。'),
        'invoiced' => $t('Team invoices prepared.', '团队账单已生成。'),
        'recorded' => $t('Team result recorded.', '团体成绩已记录。'),
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ $zh ? 'zh-CN' : 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Team Competitions | 1MA Digital</title>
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
    <style>
        .roster-member {
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:12px;
            padding:14px 0;
            border-bottom:1px solid var(--line);
            flex-wrap:wrap;
        }
        .roster-member:last-child {border-bottom:0}
        .player-check {
            display:flex;
            align-items:center;
            gap:12px;
            padding:12px;
            border:1px solid var(--line);
            border-radius:12px;
            cursor:pointer;
            margin:8px 0;
        }
        .player-check input {
            width:20px;
            min-height:20px;
            height:20px;
            accent-color:var(--accent);
        }
        .team-count {
            font-size:24px;
            font-weight:800;
        }
        .team-price {font-size:18px;font-weight:750}
        .team-warning {
            padding:12px;
            border-radius:10px;
            background:rgba(245,158,11,.10);
            margin-top:12px;
            font-size:13px;
        }
        .team-box {
            background:var(--soft);
            padding:15px;
            border-radius:12px;
            margin-top:15px;
        }
        .team-box .field {margin-bottom:10px}
    </style>
</head>

<body>
<main>

    <header class="row">
        <div>
            <div class="brand">{{ $organization->name }}</div>
            <div class="muted">1MA Digital · {{ $organization->timezone }}</div>
        </div>

        <a class="btn secondary"
           href="{{ $parent
                ? route('academy.competitions.parent')
                : route('academy.competitions.index') }}">
            {{ $t('Competitions', '比赛管理') }}
        </a>

        @if ($parent)
            <a class="btn secondary"
               href="{{ route('academy.competitions.payments.index') }}">
                {{ $t('Payments & notifications', '付款与通知') }}
            </a>
        @endif
    </header>

    <div class="section">
        <h1>
            {{ $parent
                ? $t('My team invitations', '我的团队邀请')
                : $t('Team competitions', '团体比赛管理') }}
        </h1>

        <p class="muted">Team Sparring · Team Pattern</p>
    </div>

    @if (session('team_success'))
        <div class="notice" role="status">
            {{ $messages[session('team_success')] ?? '' }}
        </div>
    @endif

    @if ($errors->any())
        <div class="notice error" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (! $parent)

        <details class="card" @if(old('_form') === 'create') open @endif>
            <summary>
                + {{ $t('Create team', '创建队伍') }}
            </summary>

            @if ($divisions->isNotEmpty())
                <form method="POST"
                      action="{{ route('academy.competitions.teams.store') }}">

                    @csrf

                    <input type="hidden" name="organization_id"
                           value="{{ $organization->id }}">

                    <input type="hidden" name="_form" value="create">

                    <label class="field">
                        {{ $t('Competition and division', '比赛及组别') }}

                        <select name="division_id" required>
                            <option value="">
                                {{ $t('Select division', '选择组别') }}
                            </option>

                            @foreach ($divisions as $division)
                                <option value="{{ $division->id }}"
                                    @selected((int) old('division_id') === (int) $division->id)>
                                    {{ $division->title }}
                                    · {{ $disciplines[$division->discipline][$lang] }}
                                    · {{ $division->name }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label class="field" style="margin-top:15px">
                        {{ $t('Team name', '队伍名称') }}

                        <input name="name"
                               required
                               maxlength="120"
                               value="{{ old('name') }}"
                               placeholder="1MA Team A">
                    </label>

                    <div class="grid" style="margin-top:15px">
                        <label class="field">
                            {{ $t('Minimum members', '最少队员人数') }}

                            <input type="number"
                                   name="minimum"
                                   min="2"
                                   max="65535"
                                   value="{{ old('minimum') }}"
                                   required>
                        </label>

                        <label class="field">
                            {{ $t('Maximum members', '最多队员人数') }}

                            <input type="number"
                                   name="maximum"
                                   min="2"
                                   max="65535"
                                   value="{{ old('maximum') }}"
                                   required>
                        </label>
                    </div>

                    <div class="actions">
                        <button class="btn" type="submit">
                            {{ $t('Create team', '创建队伍') }}
                        </button>
                    </div>
                </form>
            @else
                <p class="muted">
                    {{ $t(
                        'Publish a competition with a team division first.',
                        '请先发布包含团体项目的比赛。'
                    ) }}
                </p>
            @endif
        </details>

    @endif

    <h2 class="section">
        {{ $parent ? $t('Invitations', '团队邀请') : $t('Teams', '参赛队伍') }}
        ({{ $teams->total() }})
    </h2>

    @if ($parent)

        @forelse ($teams as $entry)

            <article class="card">

                <div class="row">
                    <div>
                        <h2>{{ $entry->team_name }}</h2>
                        <p class="muted">{{ $entry->competition_title }}</p>
                    </div>

                    <span class="tag {{ $entry->invitation_status === 'confirmed' ? 'approved' : 'pending' }}">
                        {{ $entry->invitation_status === 'confirmed'
                            ? $t('Confirmed', '已确认')
                            : $t('Invited', '等待确认') }}
                    </span>
                </div>

                <div class="sub">

                    <h3>{{ $entry->student_name }}</h3>

                    <p class="muted">
                        {{ $disciplines[$entry->discipline][$lang] ?? $entry->discipline }}
                        · {{ $entry->division_name }}
                    </p>

                    <p class="muted">{{ $entry->venue }}</p>

                    <div class="date">
                        {{ $t('Competition date', '比赛日期') }}

                        <strong>
                            {{ $date($entry->starts_at_utc, $entry->timezone) }}
                        </strong>
                    </div>
                </div>

                @if ($entry->team_status === 'draft'
                    && $entry->invitation_status === 'invited'
                    && $canRespond)

                    <form method="POST"
                          class="actions"
                          action="{{ route('academy.competitions.teams.respond', $entry->team_id) }}">

                        @csrf

                        <input type="hidden" name="organization_id"
                               value="{{ $organization->id }}">

                        <input type="hidden" name="student_id"
                               value="{{ $entry->student_id }}">

                        <button class="btn"
                                type="submit"
                                name="decision"
                                value="accept">
                            {{ $t('Accept invitation', '接受邀请') }}
                        </button>

                        <button class="btn secondary"
                                type="submit"
                                name="decision"
                                value="decline">
                            {{ $t('Decline', '拒绝邀请') }}
                        </button>

                    </form>

                @elseif ($entry->team_status === 'locked')

                    <div class="notice">
                        {{ $t('The team roster is locked.', '参赛名单已锁定。') }}
                    </div>

                @endif

                @if ($results->has($entry->id))
                    @php
                        $award = $results->get($entry->id);
                    @endphp

                    <div class="result {{ $award }}">
                        {{ $t('Team result', '团体成绩') }} ·
                        {{ $resultTypes[$award][$lang] ?? $award }}
                    </div>
                @endif

            </article>

        @empty

            <div class="card empty">
                {{ $t('No team invitations yet.', '暂无团队邀请。') }}
            </div>

        @endforelse

    @else

        @forelse ($teams as $team)

            @php
                $roster = $members->get($team->id, collect());
                $confirmed = $roster->where('status', 'confirmed');
                $invoices = $charges->get($team->id, collect());
                $award = $results->get($team->id);

                $started = \Carbon\CarbonImmutable::parse(
                    $team->starts_at_utc,
                    'UTC'
                )->lessThanOrEqualTo(now('UTC'));

                $open = $team->competition_status === 'published'
                    && \Carbon\CarbonImmutable::parse(
                        $team->registration_closes_at_utc,
                        'UTC'
                    )->greaterThan(now('UTC'));
            @endphp

            <article class="card">

                <div class="row">
                    <div>
                        <h2>{{ $team->name }}</h2>
                        <p class="muted">
                            {{ $team->competition_title }}
                        </p>
                    </div>

                    <span class="tag {{ $team->status === 'locked' ? 'approved' : 'pending' }}">
                        {{ $team->status === 'locked'
                            ? $t('Locked', '已锁定')
                            : $t('Draft', '组队中') }}
                    </span>
                </div>

                <div class="grid">
                    <div class="date">
                        <span class="muted">
                            {{ $disciplines[$team->discipline][$lang] }}
                        </span>
                        <strong>{{ $team->division_name }}</strong>
                    </div>

                    <div class="date">
                        <span class="muted">
                            {{ $t('Competition date', '比赛日期') }}
                        </span>
                        <strong>
                            {{ $date($team->starts_at_utc, $team->timezone) }}
                        </strong>
                    </div>
                </div>

                <div class="row sub">

                    <div>
                        <div class="muted">
                            {{ $t('Confirmed members', '已确认队员') }}
                        </div>

                        <div class="team-count">
                            {{ $confirmed->count() }}
                            / {{ $team->maximum_members }}
                        </div>

                        <div class="muted">
                            {{ $t('Minimum', '最低人数') }}
                            {{ $team->minimum_members }}
                        </div>
                    </div>

                    <div>
                        <div class="muted">
                            {{ $modes[$team->team_fee_mode][$lang] ?? $t('Billing mode pending', '收费模式待配置') }}
                        </div>

                        <div class="team-price">
                            {{ $team->fee_minor > 0
                                ? $money($team->fee_minor)
                                : $t('Free', '免费') }}
                        </div>
                    </div>

                </div>

                @forelse ($roster as $member)

                    <div class="roster-member">

                        <div>
                            <strong>{{ $member->name }}</strong>

                            <div class="muted">
                                {{ $member->status === 'confirmed'
                                    ? $t('Confirmed', '已确认')
                                    : $t('Waiting for parent', '等待家长确认') }}

                                @if ($member->weight_g !== null)
                                    · {{ $member->weight_g / 1000 }} kg
                                @endif
                            </div>
                        </div>

                        @if ($team->status === 'draft')

                            <form method="POST"
                                  data-confirm="{{ $t('Remove this member?', '确定移除这位队员？') }}"
                                  action="{{ route('academy.competitions.teams.remove', $team->id) }}">

                                @csrf

                                <input type="hidden" name="organization_id"
                                       value="{{ $organization->id }}">

                                <input type="hidden" name="student_id"
                                       value="{{ $member->student_id }}">

                                <button class="btn secondary" type="submit">
                                    {{ $t('Remove', '移除') }}
                                </button>

                            </form>

                        @endif

                    </div>

                @empty

                    <p class="muted">
                        {{ $t('No members invited yet.', '尚未邀请队员。') }}
                    </p>

                @endforelse

                @if ($team->status === 'draft' && $open)

                    @if ($roster->count() < $team->maximum_members)

                        <form class="actions"
                              method="POST"
                              action="{{ route('academy.competitions.teams.invite', $team->id) }}">

                            @csrf

                            <input type="hidden" name="organization_id"
                                   value="{{ $organization->id }}">

                            <label class="field">
                                {{ $t('Invite student', '邀请学员') }}

                                <select name="student_id" required>

                                    <option value="">
                                        {{ $t('Select student', '选择学员') }}
                                    </option>

                                    @foreach ($students as $student)

                                        @if (! $roster->contains('student_id', $student->id))

                                            <option value="{{ $student->id }}">
                                                {{ $student->name }}
                                                · {{ $student->student_code }}
                                            </option>

                                        @endif

                                    @endforeach

                                </select>
                            </label>

                            @if ($team->minimum_weight_g !== null
                                || $team->maximum_weight_g !== null)

                                <label class="field">
                                    {{ $t('Weight', '体重') }} (kg)

                                    <input name="weight_kg"
                                           type="number"
                                           min="0.001"
                                           max="1000"
                                           step="0.001"
                                           required>
                                </label>

                            @endif

                            <button class="btn" type="submit">
                                {{ $t('Invite', '发送邀请') }}
                            </button>

                        </form>

                    @endif

                    @if ($confirmed->count() >= $team->minimum_members
                        && $confirmed->count() === $roster->count())

                        <form method="POST"
                              class="actions"
                              data-confirm="{{ $t('Lock the confirmed roster?', '确定锁定参赛名单？') }}"
                              action="{{ route('academy.competitions.teams.lock', $team->id) }}">

                            @csrf

                            <input type="hidden" name="organization_id"
                                   value="{{ $organization->id }}">

                            <button class="btn" type="submit">
                                {{ $t('Lock roster', '锁定参赛名单') }}
                            </button>

                        </form>

                    @else

                        <div class="team-warning">
                            {{ $t(
                                'Meet the minimum team size and obtain every parent confirmation before locking.',
                                '必须达到最低人数且所有队员已获家长确认，才能锁定名单。'
                            ) }}
                        </div>

                    @endif

                @endif

                @if ($team->status === 'locked')

                    @if ($team->fee_minor > 0
                        && config('competitions.team_finance_enabled'))

                        <div class="team-box">

                            <h3>{{ $t('Team billing', '团队收费') }}</h3>

                            @if ($invoices->isEmpty())

                                <form method="POST"
                                      class="actions"
                                      data-confirm="{{ $t('Issue team invoices?', '确定生成团队账单？') }}"
                                      action="{{ route('academy.competitions.teams.issue', $team->id) }}">

                                    @csrf

                                    <input type="hidden" name="organization_id"
                                           value="{{ $organization->id }}">

                                    @if ($team->team_fee_mode === 'team_single')

                                        <label class="field">
                                            {{ $t('Paying member', '代付队员') }}

                                            <select name="payer_student_id" required>

                                                <option value="">
                                                    {{ $t('Select payer', '选择代付人') }}
                                                </option>

                                                @foreach ($confirmed as $member)
                                                    <option value="{{ $member->student_id }}">
                                                        {{ $member->name }}
                                                    </option>
                                                @endforeach

                                            </select>
                                        </label>

                                    @endif

                                    <button class="btn" type="submit">
                                        {{ $t('Issue invoices', '生成账单') }}
                                    </button>

                                </form>

                            @else

                                @foreach ($invoices as $invoice)

                                    <div class="roster-member">
                                        <div>
                                            {{ $roster->firstWhere('student_id', $invoice->student_id)?->name }}
                                        </div>

                                        <strong>
                                            {{ $money($invoice->fee_minor) }}
                                            · {{ $invoice->invoice_status }}
                                        </strong>
                                    </div>

                                @endforeach

                            @endif

                        </div>

                    @endif

                    @if ($award)

                        <div class="result {{ $award }}">
                            {{ $t('Team result', '团体成绩') }}
                            · {{ $resultTypes[$award][$lang] ?? $award }}
                        </div>

                    @elseif ($canResult && $started)

                        <details class="team-box">

                            <summary>
                                {{ $t('Record team result', '录入团体成绩') }}
                            </summary>

                            <form method="POST"
                                  data-confirm="{{ $t('Confirm team result and participating members?', '确定成绩及实际参赛队员？') }}"
                                  action="{{ route('academy.competitions.teams.result', $team->id) }}">

                                @csrf

                                <input type="hidden" name="organization_id"
                                       value="{{ $organization->id }}">

                                <p class="muted">
                                    {{ $t(
                                        'Select only members who actually participated.',
                                        '请只选择实际参赛的队员。'
                                    ) }}
                                </p>

                                @foreach ($confirmed as $member)

                                    <label class="player-check">
                                        <input type="checkbox"
                                               name="students[]"
                                               value="{{ $member->student_id }}">

                                        {{ $member->name }}
                                    </label>

                                @endforeach

                                <label class="field">
                                    {{ $t('Result', '比赛成绩') }}

                                    <select name="result" required>

                                        <option value="">
                                            {{ $t('Select result', '选择成绩') }}
                                        </option>

                                        @foreach ($resultTypes as $key => $result)
                                            <option value="{{ $key }}">
                                                {{ $result[$lang] }}
                                            </option>
                                        @endforeach

                                    </select>
                                </label>

                                <button class="btn" type="submit">
                                    {{ $t('Save team result', '保存团体成绩') }}
                                </button>

                            </form>

                        </details>

                    @endif

                @endif

            </article>

        @empty

            <div class="card empty">
                {{ $t('No teams created yet.', '尚未创建参赛队伍。') }}
            </div>

        @endforelse

    @endif

    @if ($teams->hasPages())
        {{ $teams->links() }}
    @endif

</main>

<script>
document.querySelectorAll('form[data-confirm]').forEach(form => {
    form.addEventListener('submit', event => {
        if (!window.confirm(form.dataset.confirm)) {
            event.preventDefault();
        }
    });
});
</script>

</body>
</html>
