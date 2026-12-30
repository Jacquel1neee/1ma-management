@php
    $achievement = $memberDashboard['achievements'] ?? null;

    $examLabels = [
        'pending' => ['Pending review', '等待审核'],
        'approved' => ['Approved', '已批准'],
        'rejected' => ['Rejected', '未获批准'],
        'cancelled' => ['Cancelled', '已取消'],
        'withdrawn' => ['Withdrawn', '已退出'],
        'passed' => ['Passed', '通过'],
        'failed' => ['Not passed', '未通过'],
        'absent' => ['Absent', '缺席'],
        'promoted' => ['Promoted', '已晋级'],
    ];
@endphp

@if($achievement && ($achievement['grading_enabled'] || $achievement['competitions_enabled']))

    <style>
        .fh-achievements {
            min-width:0;
        }

        .fh-medal-grid {
            display:grid;
            grid-template-columns:repeat(4,minmax(0,1fr));
            gap:12px;
            margin:22px 0 18px;
        }

        .fh-medal {
            position:relative;
            overflow:hidden;
            padding:19px 16px;
            border:1px solid var(--mp-border);
            border-radius:18px;
            min-width:0;
        }

        .fh-medal::before {
            content:"";
            height:3px;
            position:absolute;
            inset:0 0 auto;
            background:var(--medal);
        }

        .fh-medal svg {
            width:29px;
            height:29px;
            color:var(--medal);
            margin-bottom:14px;
        }

        .fh-medal strong {
            display:block;
            font-size:2rem;
            line-height:1.15;
            font-weight:800;
            font-variant-numeric:tabular-nums;
        }

        .fh-medal small {
            display:block;
            margin-top:7px;
            color:var(--mp-muted);
            font-size:.86rem;
        }

        .fh-gold {
            --medal:#d5a127;
        }

        .fh-silver {
            --medal:#94a3b8;
        }

        .fh-bronze {
            --medal:#b87342;
        }

        .fh-total {
            --medal:var(--brand,#d7192c);
        }

        .fh-award-row {
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:16px;
            padding:18px 0;
            border-bottom:1px solid var(--mp-border);
        }

        .fh-award-row:last-child {
            border-bottom:0;
        }

        .fh-award-row > div {
            min-width:0;
        }

        .fh-award-row strong {
            overflow-wrap:anywhere;
            font-weight:700;
        }

        .fh-award-badge {
            display:inline-flex;
            align-items:center;
            padding:7px 12px;
            border-radius:100px;
            font-size:.81rem;
            font-weight:700;
            background:rgba(148,163,184,.12);
            flex-shrink:0;
        }

        .fh-award-badge.fh-gold,
        .fh-award-badge.fh-silver,
        .fh-award-badge.fh-bronze {
            color:var(--medal);
            background:color-mix(
                in srgb,
                var(--medal) 12%,
                transparent
            );
        }

        .fh-award-passed {
            color:#16a34a;
            background:rgba(22,163,74,.10);
        }

        .fh-timeline {
            margin-top:22px;
            padding-left:18px;
            border-left:2px solid var(--mp-border);
        }

        .fh-timeline-item {
            position:relative;
            padding:0 0 24px 8px;
        }

        .fh-timeline-item:last-child {
            padding-bottom:0;
        }

        .fh-timeline-item::before {
            content:"";
            width:12px;
            height:12px;
            background:var(--brand,#d7192c);
            border:3px solid var(--mp-surface);
            border-radius:50%;
            position:absolute;
            left:-25px;
            top:4px;
        }

        .fh-rank-transition {
            display:flex;
            flex-wrap:wrap;
            align-items:center;
            gap:10px;
            margin:7px 0;
        }

        .fh-rank-transition strong {
            font-weight:750;
        }

        .fh-rank-arrow {
            color:var(--mp-muted);
        }

        .fh-subtitle {
            font-size:1rem;
            font-weight:700;
            margin:22px 0 6px;
        }

        .fh-achievements details summary {
            cursor:pointer;
            font-weight:650;
            padding:12px 0;
        }

        @media(max-width:620px) {
            .fh-medal-grid {
                grid-template-columns:repeat(2,minmax(0,1fr));
                gap:10px;
            }

            .fh-medal {
                padding:16px;
            }

            .fh-medal strong {
                font-size:1.75rem;
            }

            .fh-award-row {
                flex-wrap:wrap;
                gap:8px;
            }
        }
    </style>

    @if($achievement['grading_enabled'])

        <section class="fh-panel fh-achievements"
                 id="my-progress"
                 data-ui="member-grading-history">

            <div class="fh-row">

                <h2 class="fh-title"
                    data-en="My Progress"
                    data-zh="我的成长记录">
                    My Progress
                </h2>

                <span class="fh-muted">
                    {{ count($achievement['promotions']) }}

                    <span data-en="promotions"
                          data-zh="次晋级">
                        promotions
                    </span>
                </span>

            </div>

            <h3 class="fh-subtitle"
                data-en="Belt promotion history"
                data-zh="腰带晋级记录">
                Belt promotion history
            </h3>

            @if(count($achievement['promotions']))

                <div class="fh-timeline">

                    @foreach($achievement['promotions'] as $promotion)

                        <div class="fh-timeline-item">

                            <div class="fh-muted">
                                {{ $promotion['date'] }}
                            </div>

                            <div class="fh-rank-transition">

                                <span data-en="{{ $promotion['from']['en'] }}"
                                      data-zh="{{ $promotion['from']['zh'] }}">
                                    {{ $promotion['from']['en'] }}
                                </span>

                                <span class="fh-rank-arrow"
                                      aria-hidden="true">
                                    →
                                </span>

                                <strong data-en="{{ $promotion['to']['en'] }}"
                                        data-zh="{{ $promotion['to']['zh'] }}">
                                    {{ $promotion['to']['en'] }}
                                </strong>

                            </div>

                            <div class="fh-muted">
                                {{ $promotion['event'] }}
                            </div>

                        </div>

                    @endforeach

                </div>

            @else

                <p class="fh-muted"
                   data-en="No belt promotions have been recorded yet."
                   data-zh="目前尚未有晋级记录。">
                    No belt promotions have been recorded yet.
                </p>

            @endif

            <details class="fh-records">

                <summary>
                    <span data-en="Grading examinations"
                          data-zh="考试记录">
                        Grading examinations
                    </span>
                    ({{ count($achievement['examinations']) }})
                </summary>

                @forelse($achievement['examinations'] as $exam)

                    @php
                        $examState = $exam['result'] ?: $exam['status'];
                        $examLabel = $examLabels[$examState]
                            ?? ['Recorded', '已记录'];
                    @endphp

                    <div class="fh-award-row">

                        <div>
                            <strong>{{ $exam['title'] }}</strong>

                            <p class="fh-muted">

                                {{ $exam['date'] }}

                                ·

                                <span data-en="{{ $exam['target']['en'] }}"
                                      data-zh="{{ $exam['target']['zh'] }}">
                                    {{ $exam['target']['en'] }}
                                </span>

                            </p>
                        </div>

                        <span class="fh-award-badge {{ $examState === 'passed' ? 'fh-award-passed' : '' }}"
                              data-en="{{ $examLabel[0] }}"
                              data-zh="{{ $examLabel[1] }}">
                            {{ $examLabel[0] }}
                        </span>

                    </div>

                @empty

                    <p class="fh-muted"
                       data-en="No examination records available."
                       data-zh="暂无考试记录。">
                        No examination records available.
                    </p>

                @endforelse

            </details>

        </section>

    @endif

    @if($achievement['competitions_enabled'])

        <section class="fh-panel fh-achievements"
                 id="my-achievements"
                 data-ui="member-achievements">

            <div class="fh-row">

                <h2 class="fh-title"
                    data-en="My Achievements"
                    data-zh="我的成就">
                    My Achievements
                </h2>

                <span class="fh-muted">

                    {{ count($achievement['results']) }}

                    <span data-en="results"
                          data-zh="项比赛成绩">
                        results
                    </span>

                </span>

            </div>

            <div class="fh-medal-grid">

                @foreach([
                    'gold' => ['Gold', '金牌'],
                    'silver' => ['Silver', '银牌'],
                    'bronze' => ['Bronze', '铜牌'],
                    'total' => ['Total medals', '奖牌总数'],
                ] as $medalKey => $medalLabel)

                    <div class="fh-medal fh-{{ $medalKey }}">

                        <svg viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="1.8"
                             stroke-linecap="round"
                             stroke-linejoin="round"
                             aria-hidden="true">

                            @if($medalKey === 'total')

                                <path d="M7 3h10v6a5 5 0 0 1-10 0Z"/>
                                <path d="M7 5H3v2a5 5 0 0 0 5 5"/>
                                <path d="M17 5h4v2a5 5 0 0 1-5 5"/>
                                <path d="M12 14v5M7 21h10M9 19h6"/>

                            @else

                                <circle cx="12" cy="8" r="6"/>
                                <path d="M8 13l-2 9 6-3 6 3-2-9"/>
                                <path d="m10 8 1.5 1.5L15 6"/>

                            @endif

                        </svg>

                        <strong>
                            {{ $achievement['medals'][$medalKey] }}
                        </strong>

                        <small data-en="{{ $medalLabel[0] }}"
                               data-zh="{{ $medalLabel[1] }}">
                            {{ $medalLabel[0] }}
                        </small>

                    </div>

                @endforeach

            </div>

            <details class="fh-records" open>

                <summary>
                    <span data-en="Competition history"
                          data-zh="比赛历史">
                        Competition history
                    </span>
                </summary>

                @forelse($achievement['results'] as $entry)

                    <div class="fh-award-row">

                        <div>

                            <strong>{{ $entry['title'] }}</strong>

                            <p class="fh-muted">

                                <span data-en="{{ $entry['discipline']['en'] }}"
                                      data-zh="{{ $entry['discipline']['zh'] }}">
                                    {{ $entry['discipline']['en'] }}
                                </span>

                                · {{ $entry['division'] }}

                            </p>

                            <p class="fh-muted">
                                {{ $entry['date'] }}
                            </p>

                        </div>

                        <span class="fh-award-badge {{ $entry['medal'] ? 'fh-'.$entry['medal'] : '' }}"
                              data-en="{{ $entry['result']['en'] }}"
                              data-zh="{{ $entry['result']['zh'] }}">
                            {{ $entry['result']['en'] }}
                        </span>

                    </div>

                @empty

                    <p class="fh-muted"
                       data-en="Competition results will appear here once recorded."
                       data-zh="比赛成绩录入后将在这里显示。">
                        Competition results will appear here once recorded.
                    </p>

                @endforelse

            </details>

        </section>

    @endif

@endif
