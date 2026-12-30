@php
    $zh = ($organization->locale ?? 'en') === 'zh';
    $lang = $zh ? 'zh' : 'en';
    $t = static fn ($en, $cn) => $zh ? $cn : $en;

    $money = static fn ($minor) =>
        'RM '.number_format($minor / 100, 2);

    $labels = [
        'unpaid' => $t('Payment required', '等待付款'),
        'pending' => $t('Awaiting confirmation', '等待收款确认'),
        'paid' => $t('Payment confirmed', '已确认收款'),
        'partial' => $t('Partially paid', '部分付款'),
        'disputed' => $t('Requires attention', '付款需要处理'),
        'awaiting_authorization' => $t('Awaiting authorization', '等待付款授权'),
        'unavailable' => $t('Contact the academy', '请联系道馆'),
    ];

    $inboxes = [
        'individual' => $individualInbox,
        'team' => $teamInbox,
        'billing' => $billingInbox,
    ];

    $unread = collect($inboxes)->sum(
        fn ($inbox) => $inbox['unread'] ?? 0
    );
@endphp

<!DOCTYPE html>
<html lang="{{ $zh ? 'zh-CN' : 'en' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Competition Payments | 1MA Digital</title>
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
        .payment-value {
            font-size:26px;
            font-weight:800;
            letter-spacing:-.5px;
        }
        .payment-form {
            margin-top:16px;
            padding:16px;
            background:var(--soft);
            border-radius:14px;
        }
        .payment-form .field {margin-bottom:14px}
        .payment-form input {background:var(--card)}
        .unread {border-left:4px solid var(--accent)}
        .payment-help {
            padding:14px;
            background:rgba(245,158,11,.1);
            border-radius:12px;
            font-size:13px;
            margin:14px 0;
        }
        .notification-body {
            white-space:pre-line;
            overflow-wrap:anywhere;
            margin:10px 0;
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
           href="{{ route('academy.competitions.parent') }}">
            {{ $t('Competitions', '比赛报名') }}
        </a>
    </header>

    <div class="section">
        <h1>{{ $t('Payments & notifications', '比赛付款与通知') }}</h1>
    </div>

    @if (session('competition_payment') === 'submitted')
        <div class="notice" role="status">
            {{ $t(
                'Transfer proof submitted. Please wait for the recipient to confirm receipt.',
                '转账凭证已提交，请等待收款人确认到账。'
            ) }}
        </div>
    @endif

    @if ($errors->any())
        <div class="notice error" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <div class="actions">
        @if ($canPay)
            <a class="btn" href="#bills">
                {{ $t('My invoices', '我的账单') }}
            </a>
        @endif

        <a class="btn secondary" href="#notices">
            {{ $t('Notifications', '通知') }} ({{ $unread }})
        </a>
    </div>

    @if ($canPay)

        <div id="bills"></div>

        @foreach (['individual' => $individualBills, 'team' => $teamBills] as $kind => $bills)

            @if ($bills !== null)

                <h2 class="section">
                    {{ $kind === 'individual'
                        ? $t('Individual competition fees', '个人比赛费用')
                        : $t('Team competition fees', '团体比赛费用') }}

                    ({{ $bills->total() }})
                </h2>

                @forelse ($bills as $bill)

                    @php
                        $state = $states[$bill->invoice_id];
                        $status = $state['status'];
                    @endphp

                    <article class="card">

                        <div class="row">

                            <div>
                                <h2>{{ $bill->student_name }}</h2>
                                <p class="muted">{{ $bill->title }}</p>
                            </div>

                            <span class="tag {{ $status === 'paid' ? 'approved' : 'pending' }}">
                                {{ $labels[$status] }}
                            </span>

                        </div>

                        <div class="sub">
                            <h3>{{ $bill->division_name }}</h3>

                            @if ($kind === 'team')
                                <p class="muted">
                                    {{ $bill->team_name }}
                                    · {{ config('competitions.team_fee_modes.'.$bill->fee_mode.'.'.$lang, $bill->fee_mode) }}
                                </p>
                            @endif
                        </div>

                        <div class="grid">
                            <div class="date">
                                <div class="muted">
                                    {{ $t('Invoice amount', '账单金额') }}
                                </div>

                                <div class="payment-value">
                                    {{ $money($bill->fee_minor) }}
                                </div>
                            </div>

                            @if ($status !== 'unavailable')
                                <div class="date">
                                    <div class="muted">
                                        {{ $t('Outstanding balance', '未付余额') }}
                                    </div>

                                    <div class="payment-value">
                                        {{ $money($state['remaining']) }}
                                    </div>
                                </div>
                            @endif
                        </div>

                        @if ($status === 'pending')

                            <div class="payment-help">
                                {{ $t(
                                    'Your proof is being reviewed. Do not transfer again.',
                                    '转账凭证正在审核，请勿重复转账。'
                                ) }}
                            </div>

                        @elseif ($status === 'awaiting_authorization')

                            <div class="payment-help">
                                {{ $t(
                                    'Please wait for the academy to authorize this payment.',
                                    '请等待道馆授权此账单的付款。'
                                ) }}
                            </div>

                        @elseif ($status === 'disputed')

                            <div class="payment-help">
                                {{ $t(
                                    'Check the payment issue before transferring again.',
                                    '请先查看付款问题，避免重复转账。'
                                ) }}
                            </div>

                            <a class="btn secondary"
                               href="{{ route('academy.payer.index') }}">
                                {{ $t('Review payment issue', '处理付款问题') }}
                            </a>

                        @elseif ($status === 'unavailable')

                            <div class="payment-help">
                                {{ $t(
                                    'Please contact the academy before making a payment.',
                                    '请先联系道馆确认付款资料。'
                                ) }}
                            </div>

                        @endif

                        @if ($state['authorization_id']
                            && in_array($status, ['unpaid', 'partial'], true))

                            <details class="payment-form">

                                <summary>
                                    {{ $t('View receiving bank account', '查看收款银行账户') }}
                                </summary>

                                <form method="POST"
                                      action="{{ route('academy.payer.bank-details') }}">

                                    @csrf

                                    <input type="hidden"
                                           name="organization_id"
                                           value="{{ $organization->id }}">

                                    <input type="hidden"
                                           name="authorization_id"
                                           value="{{ $state['authorization_id'] }}">

                                    <label class="field">
                                        {{ $t('Confirm your password', '确认登录密码') }}

                                        <input type="password"
                                               name="password"
                                               maxlength="1024"
                                               autocomplete="current-password"
                                               required>
                                    </label>

                                    <p class="muted">
                                        {{ $t(
                                            'Access to bank details is recorded.',
                                            '查看收款账户的操作将被记录。'
                                        ) }}
                                    </p>

                                    <div class="actions">
                                        <button class="btn secondary" type="submit">
                                            {{ $t('Show bank details', '显示银行资料') }}
                                        </button>
                                    </div>
                                </form>

                            </details>

                            <details class="payment-form">

                                <summary>
                                    {{ $t('Submit transfer proof', '上传转账凭证') }}
                                </summary>

                                <form method="POST"
                                      enctype="multipart/form-data"
                                      action="{{ route('academy.competitions.payments.submit', $bill->invoice_id) }}">

                                    @csrf

                                    <input type="hidden"
                                           name="organization_id"
                                           value="{{ $organization->id }}">

                                    <input type="hidden"
                                           name="kind"
                                           value="{{ $kind }}">

                                    <input type="hidden"
                                           name="authorization_id"
                                           value="{{ $state['authorization_id'] }}">

                                    <label class="field">
                                        {{ $t('Transfer amount', '转账金额') }} (RM)

                                        <input type="number"
                                               name="amount"
                                               min="0.01"
                                               step="0.01"
                                               inputmode="decimal"
                                               max="{{ number_format($state['remaining'] / 100, 2, '.', '') }}"
                                               value="{{ number_format($state['remaining'] / 100, 2, '.', '') }}"
                                               required>
                                    </label>

                                    <label class="field">
                                        {{ $t('Transfer date', '转账日期') }}

                                        <input type="date"
                                               name="transferred_on"
                                               max="{{ now($organization->timezone)->toDateString() }}"
                                               required>
                                    </label>

                                    <label class="field">
                                        {{ $t('Bank reference', '银行参考编号') }}

                                        <input name="reference"
                                               maxlength="120"
                                               required>
                                    </label>

                                    <label class="field">
                                        {{ $t('Transfer receipt', '转账截图或收据') }}

                                        <input type="file"
                                               name="proof"
                                               accept="image/jpeg,image/png,application/pdf"
                                               required>
                                    </label>

                                    <p class="muted">JPG / PNG / PDF · 10 MB</p>

                                    <div class="payment-help">
                                        {{ $t(
                                            'Submit only after completing your bank transfer. Payment is confirmed after the recipient verifies receipt.',
                                            '请完成银行转账后才上传凭证。收款人核实到账后，系统才会确认付款。'
                                        ) }}
                                    </div>

                                    <button class="btn" type="submit">
                                        {{ $t('Submit payment proof', '提交付款凭证') }}
                                    </button>

                                </form>

                            </details>

                        @endif

                    </article>

                @empty

                    <div class="card empty">
                        {{ $t('No invoices found.', '暂无账单。') }}
                    </div>

                @endforelse

                @if ($bills->hasPages())
                    {{ $bills->links() }}
                @endif

            @endif

        @endforeach

    @endif

    <h2 class="section" id="notices">
        {{ $t('Notifications', '通知中心') }}
        ({{ $unread }})
    </h2>

    @foreach ($inboxes as $source => $inbox)

        @if ($inbox !== null)

            <h3 class="section">
                {{ match ($source) {
                    'individual' => $t('Individual competitions', '个人比赛'),
                    'team' => $t('Team competitions', '团体比赛'),
                    default => $t('Team billing', '团队账单'),
                } }}
            </h3>

            @forelse ($inbox['notifications'] as $notice)

                <article class="card {{ $notice->read_at ? '' : 'unread' }}">

                    <div class="row">
                        <h3>{{ $notice->title }}</h3>

                        @if (! $notice->read_at)
                            <span class="tag pending">
                                {{ $t('Unread', '未读') }}
                            </span>
                        @endif
                    </div>

                    <p class="notification-body">{{ $notice->message }}</p>

                    <p class="muted">
                        {{ \Carbon\CarbonImmutable::parse(
                            $notice->created_at,
                            'UTC'
                        )->setTimezone($organization->timezone)->format('d M Y · H:i') }}
                    </p>

                    @if (! $notice->read_at)

                        <form method="POST"
                              class="actions"
                              action="{{ route('academy.competitions.payments.read', [$source, $notice->id]) }}">

                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $organization->id }}">

                            <button class="btn secondary" type="submit">
                                {{ $t('Mark as read', '标记已读') }}
                            </button>
                        </form>

                    @endif

                </article>

            @empty

                <div class="card empty">
                    {{ $t('No notifications.', '暂无通知。') }}
                </div>

            @endforelse

            @if ($inbox['notifications']->hasPages())
                {{ $inbox['notifications']->links() }}
            @endif

        @endif

    @endforeach

</main>
</body>
</html>
