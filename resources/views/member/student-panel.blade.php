<style>
    .family-hub {
        margin: 28px 0 34px;
        display: grid;
        gap: 18px;
        color: var(--mp-text);
    }

    .family-hub * {
        box-sizing: border-box;
    }

    .family-hub .fh-panel {
        background: var(--mp-surface);
        border: 1px solid var(--mp-border);
        border-radius: 22px;
        padding: clamp(18px, 3vw, 28px);
        min-width: 0;
    }

    .fh-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
    }

    .fh-title {
        font-size: 1.18rem;
        font-weight: 750;
        margin: 0;
    }

    .fh-muted {
        color: var(--mp-muted);
        font-size: .86rem;
        margin: 5px 0;
    }

    .fh-select {
        font: inherit;
        color: var(--mp-text);
        background: var(--mp-surface);
        border: 1px solid var(--mp-border);
        border-radius: 12px;
        min-height: 44px;
        padding: 10px 14px;
        max-width: 100%;
    }

    .fh-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 0;
        border-radius: 12px;
        min-height: 44px;
        padding: 10px 18px;
        background: var(--brand, #d7192c);
        color: white;
        font: inherit;
        font-weight: 650;
        cursor: pointer;
    }

    .fh-identity {
        display: flex;
        align-items: center;
        gap: 18px;
        margin: 24px 0;
    }

    .fh-avatar {
        flex: 0 0 62px;
        width: 62px;
        height: 62px;
        display: grid;
        place-items: center;
        border-radius: 19px;
        background: rgba(220,38,38,.10);
        color: var(--brand,#d7192c);
        font-size: 1.45rem;
        font-weight: 800;
    }

    .fh-name {
        font-size: clamp(1.15rem, 3vw, 1.6rem);
        font-weight: 750;
        overflow-wrap: anywhere;
        margin: 0;
    }

    .fh-code {
        margin-top: 6px;
        letter-spacing: .06em;
        color: var(--mp-muted);
        font-size: .86rem;
        overflow-wrap: anywhere;
    }

    .fh-grid {
        display: grid;
        grid-template-columns: repeat(2,minmax(0,1fr));
        gap: 14px;
    }

    .fh-info {
        border-top: 1px solid var(--mp-border);
        padding-top: 16px;
    }

    .fh-info strong {
        display: block;
        margin-top: 6px;
        font-size: 1rem;
    }

    .fh-attendance {
        display: grid;
        grid-template-columns: repeat(4,minmax(0,1fr));
        gap: 12px;
        margin-top: 22px;
    }

    .fh-metric {
        padding: 16px;
        border: 1px solid var(--mp-border);
        border-radius: 16px;
        min-width: 0;
    }

    .fh-metric strong {
        display: block;
        margin-top: 7px;
        font-size: 1.65rem;
        font-weight: 800;
        font-variant-numeric: tabular-nums;
    }

    .fh-present {
        color: #16a34a;
    }

    .fh-late {
        color: #d97706;
    }

    .fh-absent {
        color: #dc2626;
    }

    .fh-history {
        padding: 15px 0;
        border-bottom: 1px solid var(--mp-border);
    }

    .fh-history:last-child {
        border-bottom: 0;
    }

    .fh-history strong {
        overflow-wrap: anywhere;
    }

    .fh-badge {
        font-size: .8rem;
        padding: 7px 12px;
        border-radius: 100px;
        font-weight: 700;
        background: rgba(148,163,184,.12);
    }

    .fh-records {
        margin-top: 20px;
    }

    .fh-records summary {
        padding: 10px 0;
        font-weight: 650;
        cursor: pointer;
    }

    .fh-empty {
        padding: 24px 0 8px;
        color: var(--mp-muted);
        text-align: center;
    }

    @media(max-width: 680px) {
        .fh-attendance {
            grid-template-columns: repeat(2,minmax(0,1fr));
        }

        .fh-metric {
            padding: 14px;
        }

        .fh-filter {
            width: 100%;
            display: flex;
            gap: 8px;
        }

        .fh-filter .fh-select {
            min-width: 0;
            flex: 1;
        }

        .fh-avatar {
            flex-basis: 52px;
            width: 52px;
            height: 52px;
        }

        .fh-identity {
            gap: 12px;
        }
    }
</style>

<section class="family-hub" data-ui="member-student-panel">

    @if(empty($memberDashboard['selected']))

        <div class="fh-panel">

            <h2 class="fh-title"
                data-en="Student profile"
                data-zh="学生资料">
                Student profile
            </h2>

            <p class="fh-muted"
               data-en="No active student profile is linked to this account. Please contact your academy."
               data-zh="目前没有关联的有效学生资料，请联系道馆。">
                No active student profile is linked to this account.
                Please contact your academy.
            </p>

        </div>

    @else

        @php
            $profile = $memberDashboard['selected'];
            $attendance = $memberDashboard['attendance'];
        @endphp

        <section class="fh-panel" id="my-children">

            <div class="fh-row">

                @if($memberDashboard['role'] === 'parent')

                    <h2 class="fh-title"
                        data-en="My Children"
                        data-zh="我的孩子">
                        My Children
                    </h2>

                @else

                    <h2 class="fh-title"
                        data-en="My Student Profile"
                        data-zh="我的学生资料">
                        My Student Profile
                    </h2>

                @endif

                @if(count($memberDashboard['students']) > 1)

                    <form method="GET"
                          class="fh-row fh-filter"
                          action="{{ route('member.dashboard') }}">

                        <input type="hidden"
                               name="month"
                               value="{{ $attendance['month'] }}">

                        <select name="child"
                                class="fh-select"
                                aria-label="Select student">

                            @foreach($memberDashboard['students'] as $child)

                                <option value="{{ $child['id'] }}"
                                    @selected($profile['id'] === $child['id'])>
                                    {{ $child['name'] }} · {{ $child['code'] }}
                                </option>

                            @endforeach

                        </select>

                        <button class="fh-button"
                                type="submit"
                                data-en="Switch"
                                data-zh="切换">
                            Switch
                        </button>

                    </form>

                @endif

            </div>

            <div class="fh-identity">

                <div class="fh-avatar" aria-hidden="true">
                    {{ mb_strtoupper(mb_substr($profile['name'], 0, 1)) }}
                </div>

                <div style="min-width:0">

                    <h3 class="fh-name">
                        {{ $profile['name'] }}
                    </h3>

                    <div class="fh-code">
                        ID · {{ $profile['code'] }}
                    </div>

                </div>

            </div>

            <div class="fh-grid">

                <div class="fh-info">

                    <span class="fh-muted"
                          data-en="Current rank"
                          data-zh="目前级别">
                        Current rank
                    </span>

                    <strong>

                        <span data-en="{{ $profile['belt'] }}"
                              data-zh="{{ $profile['belt_zh'] }}">
                            {{ $profile['belt'] }}
                        </span>

                        @if($profile['dan'])
                            · {{ $profile['dan'] }} Dan
                        @endif

                    </strong>

                </div>

                <div class="fh-info">

                    <span class="fh-muted"
                          data-en="Joined academy"
                          data-zh="入学日期">
                        Joined academy
                    </span>

                    <strong>{{ $profile['joined'] ?? '—' }}</strong>

                </div>

            </div>

        </section>

        @include('member.notification-panel')

        @include('member.membership-panel')

        @include('member.achievements-panel')

        @if($attendance['available'])

            <section class="fh-panel" id="attendance">

                <div class="fh-row">

                    <div>

                        <h2 class="fh-title"
                            data-en="Attendance"
                            data-zh="出勤记录">
                            Attendance
                        </h2>

                        <p class="fh-muted">
                            {{ $attendance['timezone'] }}
                        </p>

                    </div>

                    <form method="GET"
                          class="fh-row fh-filter"
                          action="{{ route('member.dashboard') }}#attendance">

                        <input type="hidden"
                               name="child"
                               value="{{ $profile['id'] }}">

                        <select name="month"
                                class="fh-select"
                                aria-label="Attendance month">

                            @foreach($attendance['months'] as $key => $label)

                                <option value="{{ $key }}"
                                    @selected($attendance['month'] === $key)>
                                    {{ $label }}
                                </option>

                            @endforeach

                        </select>

                        <button type="submit"
                                class="fh-button"
                                data-en="View"
                                data-zh="查看">
                            View
                        </button>

                    </form>

                </div>

                <div class="fh-attendance">

                    <div class="fh-metric">

                        <span class="fh-muted"
                              data-en="Attendance rate"
                              data-zh="出勤率">
                            Attendance rate
                        </span>

                        <strong>
                            {{ $attendance['rate'] === null ? '—' : $attendance['rate'].'%' }}
                        </strong>

                    </div>

                    <div class="fh-metric">

                        <span class="fh-muted"
                              data-en="Present"
                              data-zh="出席">
                            Present
                        </span>

                        <strong class="fh-present">
                            {{ $attendance['present'] }}
                        </strong>

                    </div>

                    <div class="fh-metric">

                        <span class="fh-muted"
                              data-en="Late"
                              data-zh="迟到">
                            Late
                        </span>

                        <strong class="fh-late">
                            {{ $attendance['late'] }}
                        </strong>

                    </div>

                    <div class="fh-metric">

                        <span class="fh-muted"
                              data-en="Absent"
                              data-zh="缺席">
                            Absent
                        </span>

                        <strong class="fh-absent">
                            {{ $attendance['absent'] }}
                        </strong>

                    </div>

                </div>

                <p class="fh-muted"
                   style="margin-top:14px"
                   data-en="Based on recorded classes only. Late arrivals count as attended."
                   data-zh="仅计算已有出勤记录的课堂，迟到视为出席。">
                    Based on recorded classes only.
                    Late arrivals count as attended.
                </p>

                @if(count($attendance['records']))

                    <details class="fh-records">

                        <summary>
                            <span data-en="Class history"
                                  data-zh="课堂记录">
                                Class history
                            </span>
                            ({{ $attendance['total'] }})
                        </summary>

                        @foreach($attendance['records'] as $record)

                            <div class="fh-row fh-history">

                                <div style="min-width:0">

                                    <strong>{{ $record['title'] }}</strong>

                                    <p class="fh-muted">
                                        {{ $record['date'] }}
                                        · {{ $record['time'] }}
                                    </p>

                                </div>

                                <span class="fh-badge fh-{{ $record['status'] }}">
                                    {{ ucfirst($record['status']) }}
                                </span>

                            </div>

                        @endforeach

                    </details>

                @else

                    <div class="fh-empty"
                         data-en="No attendance records for this month."
                         data-zh="本月暂无出勤记录。">
                        No attendance records for this month.
                    </div>

                @endif

            </section>

        @endif

    @endif

</section>
