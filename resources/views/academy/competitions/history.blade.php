@php
    $zh = ($organization->locale ?? 'en') === 'zh';
    $lang = $zh ? 'zh' : 'en';

    $t = static fn ($en, $cn) => $zh ? $cn : $en;

    $medals = [
        'gold' => $t('Gold', '金牌'),
        'silver' => $t('Silver', '银牌'),
        'bronze' => $t('Bronze', '铜牌'),
    ];

    $resultTypes = config('competitions.results', []);
    $disciplines = config('competitions.disciplines', []);
    $belts = config('academy.belts', []);
@endphp

<!DOCTYPE html>
<html lang="{{ $zh ? 'zh-CN' : 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Competition History | 1MA Digital</title>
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
        .medal-grid {
            display:grid;
            grid-template-columns:repeat(3,minmax(0,1fr));
            gap:15px;
            margin:18px 0;
        }
        .medal-card {
            background:var(--card);
            border:1px solid var(--line);
            border-radius:18px;
            padding:22px;
            min-width:0;
        }
        .medal-card.gold {border-top:4px solid #eab308}
        .medal-card.silver {border-top:4px solid #94a3b8}
        .medal-card.bronze {border-top:4px solid #b56832}
        .medal-value {
            font-size:38px;
            font-weight:800;
            letter-spacing:-1px;
            margin:8px 0;
        }
        .medal-icon {
            display:flex;
            align-items:center;
            justify-content:center;
            width:44px;
            height:44px;
            border-radius:13px;
            margin-bottom:14px;
        }
        .medal-icon svg {width:25px;height:25px}
        .gold .medal-icon {
            background:rgba(234,179,8,.13);
            color:#ca8a04;
        }
        .silver .medal-icon {
            background:rgba(148,163,184,.15);
            color:#94a3b8;
        }
        .bronze .medal-icon {
            background:rgba(181,104,50,.15);
            color:#b56832;
        }
        .total-panel {
            display:flex;
            align-items:center;
            justify-content:space-between;
            border-radius:18px;
            padding:24px;
            color:white;
            background:linear-gradient(120deg,#a71323,#dc2626);
            margin-top:18px;
            gap:14px;
        }
        .total-panel strong {
            font-size:40px;
            line-height:1;
        }
        .total-panel p {
            font-size:13px;
            opacity:.9;
        }
        .history-item {
            display:flex;
            justify-content:space-between;
            gap:16px;
            align-items:flex-start;
            padding:20px 0;
            border-bottom:1px solid var(--line);
        }
        .history-item:last-child {border-bottom:0}
        .history-item h3 {margin:4px 0}
        .history-result {
            padding:8px 14px;
            background:var(--soft);
            border-radius:12px;
            font-size:14px;
            font-weight:750;
            white-space:nowrap;
        }
        .history-result.gold {
            background:rgba(234,179,8,.15);
            color:#ca8a04;
        }
        .history-result.silver {
            background:rgba(148,163,184,.15);
        }
        .history-result.bronze {
            background:rgba(181,104,50,.15);
            color:#b56832;
        }
        .medal-breakdown {
            display:flex;
            justify-content:space-between;
            gap:8px;
            padding-top:10px;
            margin-top:10px;
            border-top:1px solid var(--line);
        }
        @media(max-width:650px) {
            .medal-grid {gap:8px}
            .medal-card {padding:13px}
            .medal-value {font-size:28px}
            .medal-breakdown {display:block}
            .medal-icon {width:35px;height:35px}
            .history-item {flex-wrap:wrap}
            .total-panel {padding:18px}
        }
    </style>
</head>

<body>
<main>

    <header class="row">
        <div>
            <div class="brand">{{ $organization->name }}</div>
            <div class="muted">1MA Digital</div>
        </div>

        <a class="btn secondary"
           href="{{ $owner
                ? route('academy.competitions.index')
                : route('academy.competitions.parent') }}">
            {{ $t('Competitions', '比赛') }}
        </a>
    </header>

    <div class="section">
        <h1>
            {{ $owner
                ? $t('Medals & competition history', '奖牌与比赛历史')
                : $t('Competition achievements', '比赛成绩与荣誉') }}
        </h1>
    </div>

    @if ($owner)

        <form method="GET"
              class="card"
              action="{{ route('academy.competitions.history') }}">

            <div class="actions" style="margin-top:0">

                <label class="field">

                    {{ $t('Competition', '选择比赛') }}

                    <select name="competition_id">

                        <option value="">
                            {{ $t('All competitions', '全部比赛') }}
                        </option>

                        @foreach ($competitions as $event)
                            <option value="{{ $event->id }}"
                                    @selected((int) $competitionId === (int) $event->id)>
                                {{ $event->title }}
                                ·
                                {{ \Carbon\CarbonImmutable::parse(
                                    $event->starts_at_utc,
                                    'UTC'
                                )->setTimezone($event->timezone)->format('d M Y') }}
                            </option>
                        @endforeach

                    </select>
                </label>

                <button class="btn" type="submit">
                    {{ $t('View medals', '查看奖牌') }}
                </button>

            </div>
        </form>

        <div class="total-panel">

            <div>
                <h2>{{ $t('Academy medals', '道馆奖牌总数') }}</h2>

                <p>
                    {{ $t(
                        'Each winning team counts as one medal.',
                        '每支获奖队伍计算一枚团体奖牌。'
                    ) }}
                </p>
            </div>

            <strong>{{ $summary['total_medals'] }}</strong>

        </div>

        <div class="medal-grid">

            @foreach ($medals as $key => $label)

                <div class="medal-card {{ $key }}">

                    <div class="medal-icon">
                        <svg viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="1.8"
                             stroke-linecap="round"
                             stroke-linejoin="round"
                             aria-hidden="true">
                            <circle cx="12" cy="8" r="6"/>
                            <path d="M8 13 6 22l6-4 6 4-2-9"/>
                            <path d="m12 5 .8 1.7 1.9.3-1.4 1.3.4 1.9-1.7-.9-1.7.9.4-1.9L9.3 7l1.9-.3Z"/>
                        </svg>
                    </div>

                    <div class="muted">{{ $label }}</div>

                    <div class="medal-value">
                        {{ $summary[$key]['total'] }}
                    </div>

                    <div class="medal-breakdown muted">

                        <div>
                            {{ $t('Individual', '个人') }}
                            {{ $summary[$key]['individual'] }}
                        </div>

                        <div>
                            {{ $t('Team', '团体') }}
                            {{ $summary[$key]['team'] }}
                        </div>

                    </div>

                </div>

            @endforeach

        </div>

    @endif

    <h2 class="section">
        {{ $t('Student competition history', '学员比赛历史') }}
    </h2>

    @if ($students->isNotEmpty())

        <form class="card"
              method="GET"
              action="{{ route('academy.competitions.history') }}">

            <div class="actions" style="margin-top:0">

                <label class="field">

                    {{ $t('Student', '学员') }}

                    <select name="student_id" required>
                        <option value="">
                            {{ $t('Select student', '选择学员') }}
                        </option>

                        @foreach ($students as $row)
                            <option value="{{ $row->id }}"
                                    @selected((int) $studentId === (int) $row->id)>
                                {{ $row->name }}

                                @if ($owner && !empty($row->student_code))
                                    · {{ $row->student_code }}
                                @endif
                            </option>
                        @endforeach
                    </select>
                </label>

                <button type="submit" class="btn">
                    {{ $t('View history', '查看历史') }}
                </button>

            </div>

        </form>

    @else

        <div class="card empty">
            {{ $t('No available students.', '暂无可查看的学员。') }}
        </div>

    @endif

    @if ($student && $history)

        <div class="total-panel">
            <div>
                <h2>{{ $student->name }}</h2>

                <p>
                    {{ $t('Total medals earned', '个人累计获得奖牌') }}
                </p>
            </div>

            <strong>{{ $history['total_medals'] }}</strong>
        </div>

        <div class="medal-grid">

            @foreach ($medals as $key => $label)

                <div class="medal-card {{ $key }}">

                    <div class="muted">{{ $label }}</div>

                    <div class="medal-value">
                        {{ $history[$key] }}
                    </div>

                </div>

            @endforeach

        </div>

        <div class="card">

            <div class="row">
                <h2>{{ $t('All results', '全部成绩') }}</h2>

                <span class="tag">
                    {{ $history['history']->count() }}
                    {{ $t('records', '条记录') }}
                </span>
            </div>

            @forelse ($history['history'] as $entry)

                <div class="history-item">

                    <div>

                        <p class="muted">
                            {{ \Carbon\CarbonImmutable::parse(
                                $entry->competition_date
                            )->format('d M Y') }}
                        </p>

                        <h3>{{ $entry->competition_title }}</h3>

                        <p>
                            {{ $disciplines[$entry->discipline][$lang] ?? $entry->discipline }}
                            · {{ $entry->division_name }}
                        </p>

                        @if ($entry->entry_type === 'team')
                            <p class="muted">
                                {{ $t('Team', '队伍') }}
                                · {{ $entry->team_name }}
                            </p>
                        @endif

                        <p class="muted">

                            {{ $t('Belt at competition', '参赛时腰带') }}

                            · {{ $belts[$entry->belt_rank][$lang] ?? $entry->belt_rank }}

                            @if ((int) $entry->dan > 0)
                                · {{ $entry->dan }} Dan
                            @endif

                        </p>
                    </div>

                    <div class="history-result {{ $entry->result }}">
                        {{ $resultTypes[$entry->result][$lang] ?? $entry->result }}
                    </div>

                </div>

            @empty

                <div class="empty">
                    {{ $t('No competition results yet.', '暂无比赛成绩。') }}
                </div>

            @endforelse

        </div>

    @endif

</main>
</body>
</html>
