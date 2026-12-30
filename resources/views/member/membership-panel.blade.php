@if(!empty($memberDashboard['billing']))

    @php
        $memberBilling = $memberDashboard['billing'];
        $memberPlan = $memberBilling['membership'];

        $memberMoney = static fn ($amount) =>
            'RM '.number_format($amount / 100, 2);

        $memberDate = static fn ($date) =>
            $date
                ? \Carbon\CarbonImmutable::parse($date)->format('d M Y')
                : '—';

        $memberStatuses = [
            'active' => ['Active', '有效'],
            'upcoming' => ['Upcoming', '即将生效'],
            'expired' => ['Expired', '已到期'],
            'paused' => ['Paused', '暂停'],
            'cancelled' => ['Cancelled', '已取消'],
            'ended' => ['Ended', '已结束'],
            'inactive' => ['Inactive', '无效'],
        ];

        $invoiceStatuses = [
            'pending' => ['Pending verification', '等待审核'],
            'partial' => ['Partially paid', '部分付款'],
            'disputed' => ['Review required', '需要处理'],
            'overdue' => ['Overdue', '已逾期'],
            'outstanding' => ['Outstanding', '待付款'],
        ];
    @endphp

    <style>
        .fh-billing-grid {
            display:grid;
            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:16px;
            margin-top:22px;
        }

        .fh-billing-cell {
            border-top:1px solid var(--mp-border);
            padding-top:15px;
            min-width:0;
        }

        .fh-billing-cell strong {
            display:block;
            margin-top:6px;
            overflow-wrap:anywhere;
            font-variant-numeric:tabular-nums;
        }

        .fh-plan-name {
            font-weight:750;
            font-size:1.35rem;
            margin:20px 0 6px;
            overflow-wrap:anywhere;
        }

        .fh-state {
            display:inline-flex;
            align-items:center;
            font-weight:650;
            font-size:.8rem;
            padding:7px 12px;
            border-radius:100px;
            background:rgba(148,163,184,.12);
        }

        .fh-state-active {
            color:#16a34a;
            background:rgba(22,163,74,.10);
        }

        .fh-state-overdue,
        .fh-state-expired,
        .fh-state-disputed {
            color:#dc2626;
            background:rgba(220,38,38,.09);
        }

        .fh-state-pending,
        .fh-state-partial,
        .fh-state-upcoming {
            color:#d97706;
            background:rgba(217,119,6,.10);
        }

        .fh-money-total {
            font-size:clamp(1.8rem,5vw,2.5rem);
            font-weight:800;
            letter-spacing:-.04em;
            margin:10px 0;
            font-variant-numeric:tabular-nums;
            overflow-wrap:anywhere;
        }

        .fh-invoice {
            display:flex;
            align-items:center;
            justify-content:space-between;
            flex-wrap:wrap;
            gap:14px;
            padding:20px 0;
            border-bottom:1px solid var(--mp-border);
        }

        .fh-invoice:last-child {
            border-bottom:0;
        }

        .fh-invoice-number {
            font-weight:700;
            overflow-wrap:anywhere;
        }

        .fh-invoice-amount {
            display:block;
            font-weight:750;
            font-size:1.1rem;
            font-variant-numeric:tabular-nums;
            margin-bottom:7px;
        }

        .fh-payment-notice {
            margin:16px 0;
            padding:14px 16px;
            border-radius:14px;
            background:rgba(217,119,6,.09);
            font-size:.9rem;
            line-height:1.6;
        }

        .fh-payment-link {
            text-decoration:none;
            margin-top:12px;
        }

        @media(max-width:600px) {
            .fh-billing-grid {
                gap:12px;
            }

            .fh-invoice > div {
                min-width:0;
            }

            .fh-payment-link {
                width:100%;
            }
        }
    </style>

    <section class="fh-panel"
             id="membership"
             data-ui="member-membership">

        <div class="fh-row">

            <h2 class="fh-title"
                data-en="Membership"
                data-zh="会员资料">
                Membership
            </h2>

            @if($memberPlan)

                @php
                    $planStatus = $memberStatuses[$memberPlan['status']]
                        ?? ['Contact academy', '请联系道馆'];
                @endphp

                <span class="fh-state fh-state-{{ $memberPlan['status'] }}"
                      data-en="{{ $planStatus[0] }}"
                      data-zh="{{ $planStatus[1] }}">
                    {{ $planStatus[0] }}
                </span>

            @endif

        </div>

        @if($memberPlan)

            <div class="fh-plan-name">
                {{ $memberPlan['name'] }}
            </div>

            <div class="fh-billing-grid">

                <div class="fh-billing-cell">

                    <span class="fh-muted"
                          data-en="Start date"
                          data-zh="开始日期">
                        Start date
                    </span>

                    <strong>
                        {{ $memberDate($memberPlan['starts_on']) }}
                    </strong>

                </div>

                <div class="fh-billing-cell">

                    <span class="fh-muted"
                          data-en="End date"
                          data-zh="结束日期">
                        End date
                    </span>

                    @if($memberPlan['ends_on'])

                        <strong>
                            {{ $memberDate($memberPlan['ends_on']) }}
                        </strong>

                    @else

                        <strong data-en="No fixed end date"
                                data-zh="无固定结束日期">
                            No fixed end date
                        </strong>

                    @endif

                </div>

                @if($memberBilling['finance_allowed'])

                    <div class="fh-billing-cell">

                        <span class="fh-muted"
                              data-en="Monthly fee"
                              data-zh="每月学费">
                            Monthly fee
                        </span>

                        <strong>
                            {{ $memberPlan['monthly_fee_minor'] !== null
                                ? $memberMoney($memberPlan['monthly_fee_minor'])
                                : '—' }}
                        </strong>

                    </div>

                    <div class="fh-billing-cell">

                        <span class="fh-muted"
                              data-en="Next billing date"
                              data-zh="下次账单日期">
                            Next billing date
                        </span>

                        <strong>
                            {{ $memberDate($memberPlan['next_billing_on']) }}
                        </strong>

                    </div>

                @endif

            </div>

        @else

            <p class="fh-muted"
               style="margin-top:18px"
               data-en="No membership has been assigned. Please contact your academy."
               data-zh="暂未分配会员配套，请联系道馆。">
                No membership has been assigned.
                Please contact your academy.
            </p>

        @endif

    </section>

    @if($memberBilling['finance_allowed'] && $memberBilling['finance_available'])

        <section class="fh-panel"
                 id="member-payments"
                 data-ui="member-payment-summary">

            <div class="fh-row">

                <h2 class="fh-title"
                    data-en="Outstanding balance"
                    data-zh="待付余额">
                    Outstanding balance
                </h2>

                <span class="fh-muted">
                    MYR
                </span>

            </div>

            <div class="fh-money-total">
                {{ $memberMoney($memberBilling['outstanding_minor']) }}
            </div>

            <p class="fh-muted"
               data-en="Open invoices you are currently authorized to pay for this student."
               data-zh="仅显示您目前获授权为这名学生支付的未结账单。">
                Open invoices you are currently authorized to pay for this student.
            </p>

            @if($memberBilling['overdue_minor'] > 0)

                <div class="fh-payment-notice">

                    <strong data-en="Overdue balance"
                            data-zh="逾期金额">
                        Overdue balance
                    </strong>

                    · {{ $memberMoney($memberBilling['overdue_minor']) }}

                    <div data-en="Please check your payment status or contact your academy."
                         data-zh="请检查付款状态或联系道馆。">
                        Please check your payment status or contact your academy.
                    </div>

                </div>

            @endif

            @if($memberBilling['pending_count'] > 0)

                <div class="fh-payment-notice">

                    <strong>
                        {{ $memberBilling['pending_count'] }}
                    </strong>

                    <span data-en="awaiting payment verification"
                          data-zh="笔付款正在等待审核">
                        awaiting payment verification
                    </span>

                    <div data-en="Please do not transfer again while verification is pending."
                         data-zh="审核期间请勿重复转账。">
                        Please do not transfer again while verification is pending.
                    </div>

                </div>

            @endif

            @forelse($memberBilling['invoices'] as $memberInvoice)

                @php
                    $paymentLabel = $invoiceStatuses[$memberInvoice['status']];
                @endphp

                <div class="fh-invoice">

                    <div>

                        <div class="fh-invoice-number">
                            {{ $memberInvoice['number'] }}
                        </div>

                        <p class="fh-muted">

                            <span data-en="Due"
                                  data-zh="截止日期">
                                Due
                            </span>

                            · {{ $memberDate($memberInvoice['due_on']) }}

                        </p>

                        @if($memberInvoice['received_minor'] > 0)

                            <p class="fh-muted">

                                <span data-en="Received"
                                      data-zh="已收款">
                                    Received
                                </span>

                                · {{ $memberMoney($memberInvoice['received_minor']) }}

                            </p>

                        @endif

                    </div>

                    <div>

                        <span class="fh-invoice-amount">
                            {{ $memberMoney($memberInvoice['remaining_minor']) }}
                        </span>

                        <span class="fh-state fh-state-{{ $memberInvoice['status'] }}"
                              data-en="{{ $paymentLabel[0] }}"
                              data-zh="{{ $paymentLabel[1] }}">
                            {{ $paymentLabel[0] }}
                        </span>

                    </div>

                </div>

            @empty

                <p class="fh-muted"
                   style="margin-top:18px"
                   data-en="No open payment requests are available for this student."
                   data-zh="目前没有此学生可供您处理的未结付款请求。">
                    No open payment requests are available for this student.
                </p>

            @endforelse

            @if(\Illuminate\Support\Facades\Route::has('academy.payer.index'))

                <a class="fh-button fh-payment-link"
                   href="{{ route('academy.payer.index') }}"
                   data-en="Open My Payments →"
                   data-zh="进入付款中心 →">
                    Open My Payments →
                </a>

                <p class="fh-muted"
                   data-en="My Payments includes your authorized payment requests across academies."
                   data-zh="付款中心包括您在各道馆获授权处理的付款请求。">
                    My Payments includes your authorized payment requests across academies.
                </p>

            @endif

        </section>

    @endif

@endif
