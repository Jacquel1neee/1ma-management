@php
    $memberNotices = $memberDashboard['member_notices'] ?? [];
    $noticeLinks = [
        'grading' => [
            'en' => 'Grading',
            'zh' => '考试通知',
            'route' => 'academy.grading.parent',
        ],
        'competitions' => [
            'en' => 'Individual competitions',
            'zh' => '个人比赛通知',
            'route' => 'academy.competitions.payments.index',
        ],
        'teams' => [
            'en' => 'Team competitions',
            'zh' => '团体比赛通知',
            'route' => 'academy.competitions.payments.index',
        ],
    ];
@endphp

@if(($memberDashboard['role'] ?? null) === 'parent' && count($memberNotices))
    <section class="fh-panel mn-panel"
             data-member-notifications
             aria-labelledby="mn-heading">

        <div class="mn-header">
            <div>
                <h2 id="mn-heading"
                    data-en="Notifications"
                    data-zh="通知中心">
                    Notifications
                </h2>

                <p>
                    {{ $memberDashboard['selected']['name'] }}
                </p>
            </div>

            @if(array_sum($memberNotices) > 0)
                <span class="mn-total">
                    {{ array_sum($memberNotices) }}
                    <span data-en="unread" data-zh="未读">
                        unread
                    </span>
                </span>
            @else
                <span class="mn-clear"
                      data-en="All caught up"
                      data-zh="暂无未读通知">
                    All caught up
                </span>
            @endif
        </div>

        <div class="mn-grid">
            @foreach($memberNotices as $key => $count)
                @php
                    $entry = $noticeLinks[$key];
                @endphp

                <a class="mn-link"
                   data-member-notice="{{ $key }}"
                   href="{{ route($entry['route']) }}">

                    <span class="mn-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="1.8"
                             stroke-linecap="round"
                             stroke-linejoin="round">
                            @if($key === 'grading')
                                <path d="M6 3h12v18H6z"/>
                                <path d="M9 8h6M9 12h6M9 16h4"/>
                            @else
                                <path d="M8 3h8v6a4 4 0 0 1-8 0z"/>
                                <path d="M8 5H4v2a4 4 0 0 0 4 4M16 5h4v2a4 4 0 0 1-4 4M12 13v6M8 21h8"/>
                            @endif
                        </svg>
                    </span>

                    <span class="mn-label"
                          data-en="{{ $entry['en'] }}"
                          data-zh="{{ $entry['zh'] }}">
                        {{ $entry['en'] }}
                    </span>

                    <span class="mn-count {{ $count > 0 ? 'mn-new' : '' }}">
                        {{ $count }}
                    </span>

                    <span aria-hidden="true">›</span>
                </a>
            @endforeach
        </div>

        <p class="mn-note"
           data-en="Counts are for the selected student. Open a section to view your authorized family notifications."
           data-zh="以上数量仅属于当前学生。进入对应页面可查看您有权访问的家庭通知。">
            Counts are for the selected student. Open a section to view your authorized family notifications.
        </p>
    </section>

    <style>
        .mn-panel .mn-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        .mn-panel h2 {
            margin: 0;
            font-size: 1.12rem;
            font-weight: 750;
        }

        .mn-panel p {
            margin: 5px 0 0;
            color: var(--mp-muted, #858b98);
            font-size: .84rem;
            overflow-wrap: anywhere;
        }

        .mn-panel .mn-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 215px), 1fr));
            gap: 12px;
            margin-top: 18px;
        }

        .mn-panel .mn-link {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
            padding: 15px;
            color: inherit;
            text-decoration: none;
            border: 1px solid var(--mp-border);
            border-radius: 15px;
            transition: border-color .15s ease;
        }

        .mn-panel .mn-link:hover,
        .mn-panel .mn-link:focus-visible {
            border-color: var(--mp-accent, #dc2626);
        }

        .mn-panel .mn-icon {
            display: grid;
            place-items: center;
            width: 38px;
            height: 38px;
            flex-shrink: 0;
            border-radius: 12px;
            background: rgba(220, 38, 38, .09);
            color: var(--mp-accent, #dc2626);
        }

        .mn-panel .mn-icon svg {
            width: 21px;
            height: 21px;
        }

        .mn-panel .mn-label {
            flex: 1;
            min-width: 0;
            font-weight: 650;
            overflow-wrap: anywhere;
        }

        .mn-panel .mn-total,
        .mn-panel .mn-count,
        .mn-panel .mn-clear {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            min-width: 26px;
            padding: 5px 10px;
            border-radius: 999px;
            font-size: .8rem;
            font-weight: 700;
            background: rgba(128, 128, 128, .1);
        }

        .mn-panel .mn-new,
        .mn-panel .mn-total {
            background: #c91c2c;
            color: #fff;
        }

        .mn-panel .mn-note {
            margin-top: 14px;
            font-size: .76rem;
            line-height: 1.5;
        }

        @media (max-width: 680px) {
            .mn-panel .mn-grid {
                grid-template-columns: 1fr;
            }

            .mn-panel .mn-link {
                padding: 13px;
                gap: 10px;
            }
        }
    </style>
@endif
