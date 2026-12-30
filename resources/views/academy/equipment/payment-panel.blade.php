@if(isset($equipmentPaymentStates[$order->id]))

    @php
        $equipmentBill = $equipmentPaymentStates[$order->id];

        $equipmentPaymentLabel = match($equipmentBill['status']) {
            'awaiting_invoice' => 'Awaiting invoice',
            'awaiting_authorization' => 'Awaiting payment authorization',
            'pending' => 'Payment under review',
            'partial' => 'Partially paid',
            'paid' => 'Payment confirmed',
            'unpaid' => 'Payment required',
            'disputed' => 'Payment needs attention',
            'cancelled' => 'Cancelled',
            default => 'Payment information unavailable',
        };
    @endphp

    @if($equipmentBill['invoice_number'])

        <section class="eq-payment-panel"
                 data-ui="equipment-payment-panel"
                 style="margin-top:18px;padding:17px;border:1px solid var(--es-line);border-radius:15px;background:var(--es-soft)">

            <div class="row">
                <strong>Payment details / 付款详情</strong>

                <span class="badge">
                    {{ $equipmentPaymentLabel }}
                </span>
            </div>

            <p class="muted" style="margin-top:8px;overflow-wrap:anywhere">
                {{ $equipmentBill['invoice_number'] }}
            </p>

            <div style="display:grid;gap:12px;margin:18px 0">

                <div class="row">
                    <span class="muted">Order total / 订单总额</span>

                    <strong>
                        RM {{ number_format($equipmentBill['total']/100,2) }}
                    </strong>
                </div>

                <div class="row">
                    <span class="muted">Confirmed / 已到账</span>

                    <strong style="color:var(--es-green)">
                        RM {{ number_format($equipmentBill['received']/100,2) }}
                    </strong>
                </div>

                <div class="row"
                     style="border-top:1px solid var(--es-line);padding-top:13px">

                    <strong>Outstanding / 剩余金额</strong>

                    <strong style="font-size:20px">
                        RM {{ number_format($equipmentBill['remaining']/100,2) }}
                    </strong>

                </div>

            </div>

            @if($equipmentBill['status'] === 'pending')

                <div class="notice" role="status">
                    Your transfer proof is awaiting verification.
                    Please do not transfer again.
                    <br>
                    转账凭证正在审核，请勿重复付款。
                </div>

            @elseif($equipmentBill['status'] === 'paid')

                <div class="notice" role="status">
                    Payment confirmed / 已确认收款
                </div>

            @elseif($equipmentBill['status'] === 'awaiting_authorization')

                <p class="muted">
                    Your academy is preparing the payment instructions.
                    <br>
                    请等待道馆开放付款。
                </p>

            @elseif($equipmentBill['status'] === 'disputed')

                <div class="error">
                    Your payment requires further review.
                    Please check your payment records before transferring again.
                    <br>
                    付款需要进一步核实，请先查看付款记录。
                </div>

                <a href="{{ route('academy.payer.index') }}"
                   class="button secondary"
                   style="margin-top:12px">
                    My Payments / 我的付款
                </a>

            @elseif(
                $equipmentBill['authorization_id']
                && in_array($equipmentBill['status'],['unpaid','partial'],true)
                && $equipmentBill['remaining'] > 0
            )

                <details style="margin-top:16px">

                    <summary style="padding:12px 0">
                        1. View bank details / 查看收款账户
                    </summary>

                    <form method="POST"
                          class="stack"
                          action="{{ route('academy.payer.bank-details') }}">

                        @csrf

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $storeOrg }}">

                        <input type="hidden"
                               name="authorization_id"
                               value="{{ $equipmentBill['authorization_id'] }}">

                        <p class="muted">
                            Confirm your account password to view the authorized receiving bank account.
                        </p>

                        <label>
                            Account password / 登录密码

                            <input type="password"
                                   name="password"
                                   autocomplete="current-password"
                                   required
                                   style="width:100%;padding:12px;border:1px solid var(--es-line);border-radius:10px;background:var(--es-card);color:inherit;margin-top:8px">
                        </label>

                        <button type="submit"
                                class="button secondary">
                            View bank details
                        </button>

                    </form>

                </details>

                <details style="margin-top:10px">

                    <summary style="padding:12px 0">
                        2. Submit transfer proof / 上传转账凭证
                    </summary>

                    <form method="POST"
                          enctype="multipart/form-data"
                          class="stack"
                          action="{{ route('academy.equipment.store.payment',$order->id) }}">

                        @csrf

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $storeOrg }}">

                        <input type="hidden"
                               name="authorization_id"
                               value="{{ $equipmentBill['authorization_id'] }}">

                        <label>
                            Transfer amount (RM) / 转账金额

                            <input type="text"
                                   inputmode="decimal"
                                   name="amount"
                                   value="{{ number_format($equipmentBill['remaining']/100,2,'.','') }}"
                                   required
                                   style="width:100%;padding:12px;border:1px solid var(--es-line);border-radius:10px;background:var(--es-card);color:inherit;margin-top:8px;font-size:16px">
                        </label>

                        <label>
                            Transfer date / 转账日期

                            <input type="date"
                                   name="transferred_on"
                                   required
                                   style="width:100%;padding:12px;border:1px solid var(--es-line);border-radius:10px;background:var(--es-card);color:inherit;margin-top:8px;font-size:16px">
                        </label>

                        <label>
                            Bank reference / 银行交易编号

                            <input type="text"
                                   name="transfer_reference"
                                   maxlength="120"
                                   required
                                   autocomplete="off"
                                   style="width:100%;padding:12px;border:1px solid var(--es-line);border-radius:10px;background:var(--es-card);color:inherit;margin-top:8px;font-size:16px">
                        </label>

                        <label>
                            Transfer receipt / 转账凭证

                            <input type="file"
                                   name="proof"
                                   accept="image/jpeg,image/png,application/pdf"
                                   required
                                   style="width:100%;max-width:100%;padding:12px;border:1px dashed var(--es-line);border-radius:10px;background:var(--es-card);color:inherit;margin-top:8px">

                            <span class="muted">
                                JPG, PNG or PDF · Maximum 10 MB
                            </span>
                        </label>

                        <label class="check">
                            <input type="checkbox"
                                   name="transfer_completed"
                                   value="1"
                                   required>

                            <span>
                                I have completed this bank transfer.
                                <br>
                                我已完成上述转账。
                            </span>
                        </label>

                        <button type="submit" class="button">
                            Submit payment proof / 提交凭证
                        </button>

                        <p class="muted">
                            Payment is confirmed only after the receiving person verifies the transfer.
                        </p>

                    </form>

                </details>

            @endif

        </section>

    @endif

@endif
