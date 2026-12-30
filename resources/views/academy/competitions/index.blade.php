@extends('layouts.management')

@section('title', 'Competitions | 1MA Digital')

@section('content')

@php
    $zh = ($organization->locale ?? 'en') === 'zh';
    $lang = $zh ? 'zh' : 'en';
    $t = static fn ($en, $cn) => $zh ? $cn : $en;
    $owner = $role === 'owner';

    $statuses = [
        'draft' => $t('Draft', '草稿'),
        'published' => $t('Published', '已发布'),
        'registration_closed' => $t('Registration closed', '报名已关闭'),
    ];

    $messages = [
        'created' => $t('Competition created.', '比赛已创建。'),
        'division' => $t('Division added.', '比赛组别已添加。'),
        'published' => $t('Competition published.', '比赛已发布。'),
        'closed' => $t('Registration closed.', '报名已关闭。'),
    ];

    $beltName = static fn ($key) =>
        $belts[$key][$lang] ?? $key;

    $money = static fn ($amount) =>
        'RM '.number_format(((int) $amount) / 100, 2);

    $kg = static fn ($grams) =>
        rtrim(rtrim(number_format($grams / 1000, 3, '.', ''), '0'), '.').' kg';
@endphp

<style>
.cm-page {
    --cm-card:var(--surface,#fff);
    --cm-text:var(--text,#18181b);
    --cm-muted:var(--muted,#71717a);
    --cm-border:var(--border,#e4e4e7);
    --cm-soft:var(--background,#f7f7f8);
    --cm-red:#dc2626;
    color:var(--cm-text);
    max-width:1180px;
    width:100%;
    margin:0 auto;
    padding-bottom:48px;
}
.cm-page * {box-sizing:border-box}
.cm-page h1,.cm-page h2,.cm-page h3,.cm-page p {
    margin:0;
}
.cm-page h1 {
    font-size:clamp(26px,3vw,36px);
    line-height:1.2;
    letter-spacing:-.8px;
    font-weight:800;
}
.cm-page h2 {font-size:20px;font-weight:750}
.cm-page h3 {font-size:16px;font-weight:700}
.cm-muted {color:var(--cm-muted);font-size:13px;line-height:1.7}
.cm-head,.cm-row {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:14px;
    flex-wrap:wrap;
}
.cm-head {margin-bottom:24px}
.cm-head p {margin-top:8px}
.cm-card {
    background:var(--cm-card);
    border:1px solid var(--cm-border);
    border-radius:18px;
    padding:22px;
    margin-bottom:18px;
    min-width:0;
}
.cm-stats {
    display:grid;
    grid-template-columns:repeat(3,minmax(0,1fr));
    gap:16px;
    margin-bottom:20px;
}
.cm-stat {
    display:block;
    color:inherit;
    text-decoration:none;
    padding:22px;
    background:var(--cm-card);
    border:1px solid var(--cm-border);
    border-radius:18px;
}
.cm-stat:hover {border-color:var(--cm-red)}
.cm-stat strong {
    display:block;
    font-size:32px;
    margin-top:9px;
    font-weight:800;
}
.cm-dot {
    width:8px;
    height:8px;
    display:inline-block;
    border-radius:50%;
    margin-right:7px;
    background:#94a3b8;
}
.cm-dot.published {background:#22c55e}
.cm-dot.registration_closed {background:#f59e0b}
.cm-page summary {
    cursor:pointer;
    font-size:15px;
    font-weight:700;
}
.cm-page details[open]>summary {margin-bottom:20px}
.cm-grid {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:16px;
}
.cm-field {
    display:flex;
    flex-direction:column;
    gap:7px;
    min-width:0;
    font-size:13px;
    font-weight:600;
}
.cm-wide {grid-column:1/-1}
.cm-page input,
.cm-page select,
.cm-page textarea {
    color:var(--cm-text);
    background:var(--cm-soft);
    border:1px solid var(--cm-border);
    border-radius:11px;
    min-height:45px;
    font:inherit;
    padding:11px 13px;
    width:100%;
    min-width:0;
}
.cm-page input:focus,
.cm-page select:focus,
.cm-page textarea:focus {
    outline:2px solid rgba(220,38,38,.3);
    border-color:var(--cm-red);
}
.cm-page textarea {resize:vertical;min-height:90px}
.cm-btn {
    display:inline-flex;
    justify-content:center;
    align-items:center;
    gap:8px;
    appearance:none;
    font:inherit;
    font-weight:700;
    font-size:14px;
    line-height:1.4;
    text-decoration:none;
    border-radius:11px;
    padding:12px 18px;
    cursor:pointer;
    background:var(--cm-red);
    color:white;
    border:1px solid transparent;
    min-height:44px;
}
.cm-btn:hover {filter:brightness(1.08)}
.cm-btn.secondary {
    background:var(--cm-card);
    color:var(--cm-text);
    border-color:var(--cm-border);
}
.cm-actions {
    display:flex;
    gap:10px;
    align-items:center;
    flex-wrap:wrap;
    margin-top:18px;
}
.cm-actions form {margin:0}
.cm-filter {
    display:grid;
    grid-template-columns:2fr 1fr auto auto;
    gap:12px;
    align-items:end;
}
.cm-badge {
    display:inline-flex;
    align-items:center;
    color:var(--cm-muted);
    border:1px solid var(--cm-border);
    border-radius:30px;
    font-size:12px;
    padding:7px 12px;
}
.cm-schedule {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    margin:18px 0;
    gap:12px;
}
.cm-schedule>div {
    padding:15px;
    background:var(--cm-soft);
    border-radius:12px;
}
.cm-schedule strong {
    display:block;
    margin-top:6px;
    font-size:15px;
}
.cm-division {
    border-top:1px solid var(--cm-border);
    padding:16px 0;
}
.cm-division:last-child {padding-bottom:0}
.cm-price {
    font-size:16px;
    font-weight:750;
}
.cm-inner {
    padding:17px;
    border:1px dashed var(--cm-border);
    border-radius:14px;
    margin-top:18px;
}
.cm-alert {
    margin-bottom:18px;
    padding:15px;
    border-radius:12px;
    border:1px solid #22c55e;
    background:rgba(34,197,94,.08);
}
.cm-alert.error {
    background:rgba(239,68,68,.08);
    border-color:#ef4444;
}
.cm-empty {padding:48px 20px;text-align:center}
.cm-empty p {margin-top:8px}
.cm-page [hidden] {display:none!important}
.cm-page .cm-description {
    white-space:pre-line;
    overflow-wrap:anywhere;
    margin-top:12px;
}
.cm-page h2,.cm-page h3 {overflow-wrap:anywhere}
.cm-page .cm-label {
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:1px;
    font-weight:700;
    color:var(--cm-muted);
    margin-bottom:5px;
}
@media(max-width:740px) {
    .cm-grid,.cm-schedule {grid-template-columns:1fr}
    .cm-filter {grid-template-columns:1fr 1fr}
    .cm-filter label:first-child {grid-column:1/-1}
    .cm-card {padding:16px;border-radius:15px}
    .cm-stats {gap:8px}
    .cm-stat {padding:13px}
    .cm-stat strong {font-size:25px}
    .cm-stat .cm-muted {font-size:11px}
    .cm-page input,.cm-page select,.cm-page textarea {
        font-size:16px;
    }
    .cm-actions .cm-btn {width:100%}
    .cm-actions form {width:100%}
}
</style>

<div class="cm-page">

    <header class="cm-head">
        <div>
            <h1>{{ $t('Competitions', '比赛管理') }}</h1>

            <p class="cm-muted">
                {{ $organization->name }}
                · {{ $organization->timezone }}
            </p>
        </div>


        @if (
            $owner
            && config('competitions.registration_enabled', false)
            && app(\App\Services\OrganizationAuthorization::class)->allows(
                auth()->user(),
                request()->session(),
                'competitions.approve'
            )
        )
            <a href="{{ route('academy.competitions.review') }}"
               class="cm-btn secondary">
                {{ $t('Review registrations', '审核比赛报名') }}
            </a>
        @endif

        @if (
            $owner
            && config('competitions.teams_enabled', false)
            && config('competitions.registration_enabled', false)
        )
            <a class="cm-btn secondary"
               href="{{ route('academy.competitions.teams.index') }}">
                {{ $t('Team competitions', '团体比赛') }}
            </a>
        @endif

        @if (
            $owner
            && config('competitions.results_enabled', false)
            && config('competitions.registration_enabled', false)
        )
            <a class="cm-btn secondary"
               href="{{ route('academy.competitions.history') }}">
                {{ $t('Medals & history', '奖牌与历史') }}
            </a>
        @endif

        <a href="#competition-create"
           class="cm-btn"
           data-open-competition>
            + {{ $t('Create competition', '创建比赛') }}
        </a>
    </header>

    @if (session('competition_success'))
        <div class="cm-alert" role="status">
            {{ $messages[session('competition_success')] ?? '' }}
        </div>
    @endif

    @if ($errors->any())
        <div class="cm-alert error" role="alert">
            <strong>{{ $t('Please check the form.', '请检查填写的资料。') }}</strong>

            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="cm-stats">
        @foreach ($statuses as $key => $label)
            <a class="cm-stat"
               href="{{ route('academy.competitions.index', ['status' => $key]) }}">
                <span class="cm-muted">
                    <span class="cm-dot {{ $key }}"></span>
                    {{ $label }}
                </span>

                <strong>{{ (int) ($summary[$key] ?? 0) }}</strong>
            </a>
        @endforeach
    </div>

    <details class="cm-card"
             id="competition-create"
             @if (old('_competition_form') === 'create') open @endif>

        <summary>
            + {{ $t('Create competition', '创建比赛') }}
        </summary>

        <form method="POST"
              action="{{ route('academy.competitions.store') }}">

            @csrf

            <input type="hidden"
                   name="organization_id"
                   value="{{ $organization->id }}">

            <input type="hidden"
                   name="_competition_form"
                   value="create">

            <div class="cm-grid">

                <label class="cm-field cm-wide">
                    {{ $t('Competition name', '比赛名称') }} *

                    <input name="title"
                           required
                           maxlength="255"
                           placeholder="GTF Championship"
                           value="{{ old('title') }}">
                </label>

                <label class="cm-field">
                    {{ $t('Organizer', '主办方') }}

                    <input name="organizer"
                           maxlength="255"
                           value="{{ old('organizer') }}">
                </label>

                <label class="cm-field">
                    {{ $t('Venue', '比赛地点') }}

                    <input name="venue"
                           maxlength="255"
                           value="{{ old('venue') }}">
                </label>

                <label class="cm-field">
                    {{ $t('Competition date', '比赛日期') }} *

                    <input type="date"
                           name="competition_date"
                           required
                           value="{{ old('competition_date') }}">
                </label>

                <label class="cm-field">
                    {{ $t('Competition time', '比赛时间') }} *

                    <input type="time"
                           name="competition_time"
                           required
                           value="{{ old('competition_time', '09:00') }}">
                </label>

                <label class="cm-field">
                    {{ $t('Registration deadline', '报名截止日期') }} *

                    <input type="date"
                           name="deadline_date"
                           required
                           value="{{ old('deadline_date') }}">
                </label>

                <label class="cm-field">
                    {{ $t('Closing time', '报名截止时间') }} *

                    <input type="time"
                           name="deadline_time"
                           required
                           value="{{ old('deadline_time', '23:59') }}">
                </label>

                <label class="cm-field cm-wide">
                    {{ $t('Competition details', '比赛详情') }}

                    <textarea name="description"
                              maxlength="5000"
                              rows="4">{{ old('description') }}</textarea>
                </label>

            </div>

            <div class="cm-actions">
                <button class="cm-btn" type="submit">
                    {{ $t('Save draft', '保存草稿') }}
                </button>

                <span class="cm-muted">
                    {{ $t('All times follow the academy timezone.', '所有时间均以道馆时区为准。') }}
                </span>
            </div>
        </form>
    </details>

    <form class="cm-card cm-filter"
          method="GET"
          action="{{ route('academy.competitions.index') }}">

        <label class="cm-field">
            {{ $t('Search', '搜索') }}

            <input name="search"
                   maxlength="100"
                   value="{{ $filters['search'] ?? '' }}"
                   placeholder="{{ $t('Competition, organizer or venue', '比赛、主办方或地点') }}">
        </label>

        <label class="cm-field">
            {{ $t('Status', '状态') }}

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

        <button class="cm-btn" type="submit">
            {{ $t('Search', '搜索') }}
        </button>

        <a class="cm-btn secondary"
           href="{{ route('academy.competitions.index') }}">
            {{ $t('Reset', '重置') }}
        </a>

    </form>

    @forelse ($events as $event)

        @php
            $groups = $divisions->get($event->id, collect());

            $starts = \Carbon\CarbonImmutable::parse(
                $event->getRawOriginal('starts_at_utc'),
                'UTC'
            )->setTimezone($event->timezone);

            $deadline = \Carbon\CarbonImmutable::parse(
                $event->getRawOriginal('registration_closes_at_utc'),
                'UTC'
            )->setTimezone($event->timezone);

            $formKey = 'division-'.$event->id;

            $fieldValue = static fn ($key, $default = '') =>
                old('_competition_form') === $formKey
                    ? old($key, $default)
                    : $default;
        @endphp

        <article class="cm-card" id="competition-{{ $event->id }}">

            <div class="cm-row">
                <div>
                    <h2>{{ $event->title }}</h2>

                    <p class="cm-muted">
                        {{ $event->organizer }}
                        @if ($event->organizer && $event->venue)
                            ·
                        @endif
                        {{ $event->venue }}
                    </p>
                </div>

                <span class="cm-badge">
                    <span class="cm-dot {{ $event->status }}"></span>
                    {{ $statuses[$event->status] ?? $event->status }}
                </span>
            </div>

            <div class="cm-schedule">

                <div>
                    <span class="cm-muted">
                        {{ $t('Competition date', '比赛日期') }}
                    </span>

                    <strong>{{ $starts->format('d M Y · H:i') }}</strong>
                </div>

                <div>
                    <span class="cm-muted">
                        {{ $t('Registration deadline', '报名截止') }}
                    </span>

                    <strong>{{ $deadline->format('d M Y · H:i') }}</strong>
                </div>

            </div>

            @if ($event->description)
                <p class="cm-description cm-muted">{{ $event->description }}</p>
            @endif

            <div class="cm-row" style="margin:20px 0 12px">
                <h3>
                    {{ $t('Divisions', '比赛组别') }}
                    ({{ $groups->count() }})
                </h3>
            </div>

            @forelse ($groups as $division)

                <div class="cm-division">

                    <div class="cm-row">

                        <div>
                            <p class="cm-label">
                                {{ $disciplines[$division->discipline][$lang] ?? $division->discipline }}
                            </p>

                            <h3>{{ $division->name }}</h3>
                        </div>

                        @if ($owner)
                            <div>
                                <div class="cm-price">
                                    {{ $division->fee_minor == 0
                                        ? $t('Free', '免费')
                                        : $money($division->fee_minor) }}
                                </div>

                                @if ($division->team_fee_mode)
                                    <p class="cm-muted">
                                        {{ $feeModes[$division->team_fee_mode][$lang] ?? $division->team_fee_mode }}
                                    </p>
                                @endif
                            </div>
                        @endif

                    </div>

                    <div class="cm-muted" style="margin-top:8px">

                        @if ($division->gender)
                            {{ $division->gender === 'male'
                                ? $t('Male', '男子')
                                : $t('Female', '女子') }}
                            ·
                        @else
                            {{ $t('Open gender', '不限性别') }} ·
                        @endif

                        @if ($division->minimum_age !== null)
                            {{ $t('Min age', '最低年龄') }}
                            {{ $division->minimum_age }}
                        @endif

                        @if ($division->maximum_age !== null)
                            {{ $t('Max age', '最高年龄') }}
                            {{ $division->maximum_age }}
                        @endif

                        @if ($division->minimum_belt)
                            · {{ $t('Min belt', '最低腰带') }}
                            {{ $beltName($division->minimum_belt) }}
                        @endif

                        @if ($division->maximum_belt)
                            · {{ $t('Max belt', '最高腰带') }}
                            {{ $beltName($division->maximum_belt) }}
                        @endif

                        @if ($division->minimum_weight_g !== null)
                            · ≥ {{ $kg($division->minimum_weight_g) }}
                        @endif

                        @if ($division->maximum_weight_g !== null)
                            · ≤ {{ $kg($division->maximum_weight_g) }}
                        @endif

                    </div>
                </div>

            @empty
                <p class="cm-muted">
                    {{ $t('No divisions have been added.', '尚未添加比赛组别。') }}
                </p>
            @endforelse

            @if ($owner && $event->status === 'draft')

                <details class="cm-inner"
                         @if (old('_competition_form') === $formKey) open @endif>

                    <summary>
                        + {{ $t('Add division', '添加比赛组别') }}
                    </summary>

                    <form method="POST"
                          data-division-form
                          action="{{ route('academy.competitions.division', $event->id) }}">

                        @csrf

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $organization->id }}">

                        <input type="hidden"
                               name="_competition_form"
                               value="{{ $formKey }}">

                        <div class="cm-grid">

                            <label class="cm-field">
                                {{ $t('Discipline', '比赛项目') }} *

                                <select name="discipline"
                                        data-discipline
                                        required>

                                    @foreach ($disciplines as $key => $discipline)
                                        <option value="{{ $key }}"
                                                @selected($fieldValue('discipline') === $key)>
                                            {{ $discipline[$lang] }}
                                        </option>
                                    @endforeach

                                </select>
                            </label>

                            <label class="cm-field">
                                {{ $t('Division name', '组别名称') }} *

                                <input name="name"
                                       maxlength="150"
                                       required
                                       placeholder="Junior A"
                                       value="{{ $fieldValue('name') }}">
                            </label>

                            <label class="cm-field">
                                {{ $t('Gender', '性别') }}

                                <select name="gender">
                                    <option value="">
                                        {{ $t('Open', '不限') }}
                                    </option>

                                    <option value="male"
                                            @selected($fieldValue('gender') === 'male')>
                                        {{ $t('Male', '男子') }}
                                    </option>

                                    <option value="female"
                                            @selected($fieldValue('gender') === 'female')>
                                        {{ $t('Female', '女子') }}
                                    </option>
                                </select>
                            </label>

                            <label class="cm-field">
                                {{ $t('Registration fee', '报名费') }} (RM) *

                                <input type="number"
                                       name="fee_rm"
                                       inputmode="decimal"
                                       min="0"
                                       max="999999.99"
                                       step="0.01"
                                       required
                                       value="{{ $fieldValue('fee_rm', '0.00') }}">
                            </label>

                            <label class="cm-field cm-wide"
                                   data-team-mode>

                                {{ $t('Team billing mode', '团队收费模式') }}

                                <select name="team_fee_mode">

                                    <option value="">
                                        {{ $t('Select for team events only', '仅团体项目需要选择') }}
                                    </option>

                                    @foreach ($feeModes as $key => $mode)
                                        @if ($teamFinance || $key === 'free')
                                            <option value="{{ $key }}"
                                                    @selected($fieldValue('team_fee_mode') === $key)>
                                                {{ $mode[$lang] }}
                                            </option>
                                        @endif
                                    @endforeach

                                </select>

                                <span class="cm-muted">
                                    {{ $t(
                                        'Per player charges each member. Split and single payer use the total team fee.',
                                        '按人收费为每位队员的费用，平分及整队代付填写整队总费用。'
                                    ) }}
                                </span>

                            </label>

                            @foreach (['minimum', 'maximum'] as $bound)
                                <label class="cm-field">

                                    {{ $bound === 'minimum'
                                        ? $t('Minimum age', '最低年龄')
                                        : $t('Maximum age', '最高年龄') }}

                                    <input type="number"
                                           name="{{ $bound }}_age"
                                           min="0"
                                           max="150"
                                           step="1"
                                           value="{{ $fieldValue($bound.'_age') }}">
                                </label>
                            @endforeach

                            @foreach (['minimum', 'maximum'] as $bound)
                                <label class="cm-field">

                                    {{ $bound === 'minimum'
                                        ? $t('Minimum belt', '最低腰带')
                                        : $t('Maximum belt', '最高腰带') }}

                                    <select name="{{ $bound }}_belt">
                                        <option value="">
                                            {{ $t('No restriction', '不限') }}
                                        </option>

                                        @foreach ($belts as $key => $belt)
                                            <option value="{{ $key }}"
                                                    @selected($fieldValue($bound.'_belt') === $key)>
                                                {{ $belt[$lang] ?? $key }}
                                            </option>
                                        @endforeach
                                    </select>
                                </label>
                            @endforeach

                            @foreach (['minimum', 'maximum'] as $bound)
                                <label class="cm-field">

                                    {{ $bound === 'minimum'
                                        ? $t('Minimum weight', '最低体重')
                                        : $t('Maximum weight', '最高体重') }}
                                    (kg)

                                    <input type="number"
                                           inputmode="decimal"
                                           name="{{ $bound }}_weight_kg"
                                           min="0.001"
                                           max="1000"
                                           step="0.001"
                                           value="{{ $fieldValue($bound.'_weight_kg') }}">
                                </label>
                            @endforeach

                        </div>

                        <div class="cm-actions">

                            <button class="cm-btn" type="submit">
                                {{ $t('Save division', '保存组别') }}
                            </button>

                            <span class="cm-muted">
                                {{ $t('Leave optional restrictions blank for open divisions.', '不限条件的组别可以留空。') }}
                            </span>

                        </div>

                    </form>
                </details>

            @endif

            <div class="cm-actions">

                @if ($event->status === 'draft' && $groups->isNotEmpty())

                    <form method="POST"
                          data-confirm="{{ $t('Publish this competition? Divisions will be locked.', '确定发布比赛？发布后组别将锁定。') }}"
                          action="{{ route('academy.competitions.publish', $event->id) }}">

                        @csrf

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $organization->id }}">

                        <button class="cm-btn" type="submit">
                            {{ $t('Publish competition', '发布比赛') }}
                        </button>
                    </form>

                @elseif ($event->status === 'published')

                    <form method="POST"
                          data-confirm="{{ $t('Close registration for this competition?', '确定关闭这场比赛的报名？') }}"
                          action="{{ route('academy.competitions.close', $event->id) }}">

                        @csrf

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $organization->id }}">

                        <button class="cm-btn secondary" type="submit">
                            {{ $t('Close registration', '关闭报名') }}
                        </button>
                    </form>

                @endif

            </div>

        </article>

    @empty

        <div class="cm-card cm-empty">

            <h2>
                {{ $t('No competitions found', '暂无比赛') }}
            </h2>

            <p class="cm-muted">
                {{ $t('Create a competition or change your filters.', '创建比赛或调整搜索条件。') }}
            </p>

        </div>

    @endforelse

    @if ($events->hasPages())
        <div class="cm-card">
            {{ $events->links() }}
        </div>
    @endif

</div>

<script>
(() => {
    const root = document.querySelector('.cm-page');

    if (!root) return;

    root.querySelectorAll('[data-division-form]').forEach(form => {
        const discipline = form.querySelector('[data-discipline]');
        const wrapper = form.querySelector('[data-team-mode]');
        const mode = wrapper.querySelector('select');

        const refresh = () => {
            const team = [
                'team_sparring',
                'team_pattern'
            ].includes(discipline.value);

            wrapper.hidden = !team;
            mode.disabled = !team;

            if (!team) {
                mode.value = '';
            }
        };

        discipline.addEventListener('change', refresh);
        refresh();
    });

    root.querySelector('[data-open-competition]')
        ?.addEventListener('click', () => {
            const panel = document.getElementById('competition-create');

            if (panel) {
                panel.open = true;
            }
        });

    root.querySelectorAll('form[data-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.confirm)) {
                event.preventDefault();
            }
        });
    });
})();
</script>

@endsection
