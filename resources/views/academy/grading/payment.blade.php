@php
    $payment = $payments[$application->id] ?? null;

    $paymentLabels = [
        'free' => $t('Free examination', '免费考试'),
        'paid' => $t('Payment confirmed', '已确认收款'),
        'pending' => $t('Awaiting receipt confirmation', '等待收款人确认'),
        'partial' => $t('Partially paid', '已支付部分金额'),
        'unpaid' => $t('Payment required', '等待付款'),
        'disputed' => $t('Payment requires attention', '付款需要处理'),
        'awaiting_invoice' => $t('Awaiting invoice', '等待开单'),
        'awaiting_authorization' => $t('Awaiting payment authorization', '等待付款授权'),
        'unavailable' => $t('Contact the academy', '请联系道馆'),
    ];
@endphp

@if ($payment)

    <div class="child">

        <div class="row">
            <strong>{{ $t('Payment', '付款状态') }}</strong>

            <span class="pill {{
                in_array($payment['status'], ['paid', 'free'], true)
                    ? 'approved'
                    : ($payment['status'] === 'disputed'
                        ? 'rejected'
                        : 'pending')
            }}">
                {{ $paymentLabels[$payment['status']] }}
            </span>
        </div>

        @if (in_array(
            $payment['status'],
            ['unpaid', 'partial', 'pending', 'awaiting_authorization'],
            true
        ))
            <div class="row" style="margin-top:12px">
                <span class="muted">
                    {{ $t('Outstanding balance', '未付余额') }}
                </span>

                <strong>
                    RM {{ number_format($payment['remaining'] / 100, 2) }}
                </strong>
            </div>
        @endif

        @if ($payment['status'] === 'pending')
            <p class="muted" style="margin-top:12px">
                {{ $t(
                    'Your proof has been received. Please wait for confirmation before making another transfer.',
                    '付款凭证已提交，请等待收款人确认，避免重复转账。'
                ) }}
            </p>
        @endif

        @if ($payment['status'] === 'disputed')
            <p class="muted" style="margin-top:12px">
                {{ $t(
                    'Please review your payment history before submitting a correction.',
                    '请先查看付款记录及处理原因，再进行更正。'
                ) }}
            </p>
        @endif

        @if ($payment['status'] === 'awaiting_authorization')
            <p class="muted" style="margin-top:12px">
                {{ $t(
                    'The academy must authorize this payment before you can submit a receipt.',
                    '道馆授权付款后，您即可提交转账凭证。'
                ) }}
            </p>
        @endif


        @if (
            $payment['can_submit']
            && $payment['authorization_id']
            && \Illuminate\Support\Facades\Route::has(
                'academy.payer.bank-details'
            )
        )

            <details>
                <summary>
                    {{ $t(
                        'View receiving bank details',
                        '查看收款银行资料'
                    ) }}
                </summary>

                <form method="POST"
                    action="{{ route('academy.payer.bank-details') }}">

                    @csrf

                    <input type="hidden"
                        name="organization_id"
                        value="{{ $organization->id }}">

                    <input type="hidden"
                        name="authorization_id"
                        value="{{ $payment['authorization_id'] }}">

                    <label>
                        {{ $t('Confirm your password', '确认登录密码') }}

                        <input type="password"
                            name="password"
                            autocomplete="current-password"
                            maxlength="1024"
                            required>
                    </label>

                    <p class="muted">
                        {{ $t(
                            'Access to bank details is recorded.',
                            '查看银行资料的操作将被记录。'
                        ) }}
                    </p>

                    <div class="actions">
                        <button type="submit">
                            {{ $t('Show bank details', '显示银行资料') }}
                        </button>
                    </div>

                </form>

            </details>

        @endif

        @if (
            isset($payment['correction'])
            && $payment['authorization_id']
        )

            @php
                $correction = $payment['correction'];

                $wrongProof =
                    $correction['issue_code'] === 'wrong_proof';
            @endphp

            <div class="divider"></div>

            @if ($wrongProof)

                <strong>
                    {{ $t(
                        'Replace incorrect payment proof',
                        '更换错误付款凭证'
                    ) }}
                </strong>

                <p class="muted">
                    {{ $t(
                        'Upload the correct receipt for the original transfer. Do not transfer again.',
                        '请上传原本转账的正确凭证，无需再次转账。'
                    ) }}
                </p>

                <div class="child">

                    <p>
                        RM {{ number_format(
                            $correction['amount_minor'] / 100,
                            2
                        ) }}
                    </p>

                    <p class="muted">
                        {{ $correction['transferred_on'] }}
                    </p>

                    <p class="muted">
                        {{ $correction['reference'] }}
                    </p>

                </div>

                <form method="POST"
                    enctype="multipart/form-data"
                    action="{{ route('academy.payer.submit') }}">

                    @csrf

                    <input type="hidden"
                        name="organization_id"
                        value="{{ $organization->id }}">

                    <input type="hidden"
                        name="authorization_id"
                        value="{{ $payment['authorization_id'] }}">

                    <input type="hidden"
                        name="previous_submission_id"
                        value="{{ $correction['id'] }}">

                    <input type="hidden"
                        name="amount"
                        value="{{ number_format(
                            $correction['amount_minor'] / 100,
                            2,
                            '.',
                            ''
                        ) }}">

                    <input type="hidden"
                        name="transferred_on"
                        value="{{ $correction['transferred_on'] }}">

                    <input type="hidden"
                        name="transfer_reference"
                        value="{{ $correction['reference'] }}">

                    <label>
                        {{ $t(
                            'Correct payment receipt',
                            '正确的付款凭证'
                        ) }}

                        <input type="file"
                            name="proof"
                            accept="image/jpeg,image/png,application/pdf"
                            required>
                    </label>

                    <p class="muted">JPG / PNG / PDF · 10 MB</p>

                    <label style="margin-top:14px">
                        <input type="checkbox"
                            name="transfer_completed"
                            value="1"
                            required>

                        {{ $t(
                            'I confirm this receipt belongs to the original transfer.',
                            '我确认此凭证属于原本的转账。'
                        ) }}
                    </label>

                    <button type="submit">
                        {{ $t(
                            'Submit corrected receipt',
                            '重新提交正确凭证'
                        ) }}
                    </button>

                </form>

            @else

                <p class="muted">
                    {{ $t(
                        'The recipient has not confirmed receipt. Verify the original transfer before taking further action.',
                        '收款人尚未确认到账，请先核对原本的银行转账记录。'
                    ) }}
                </p>

                <div class="actions">
                    <a class="link"
                        href="{{ route('academy.payer.index') }}">
                        {{ $t(
                            'Review payment history',
                            '查看记录及处理付款'
                        ) }}
                    </a>
                </div>

            @endif

        @elseif ($payment['status'] === 'disputed')

            <p class="muted">
                {{ $t(
                    'Please contact the academy to reconcile this payment.',
                    '请联系道馆核对实际到账情况。'
                ) }}
            </p>

        @endif

        @if ($payment['can_submit'])

            <details>
                <summary>
                    {{ $t('Submit transfer proof', '上传转账凭证') }}
                </summary>

                <form
                    method="POST"
                    enctype="multipart/form-data"
                    action="{{ route(
                        'academy.grading.parent.payment',
                        $application->id
                    ) }}">

                    @csrf

                    <input type="hidden"
                        name="organization_id"
                        value="{{ $organization->id }}">

                    <input type="hidden"
                        name="authorization_id"
                        value="{{ $payment['authorization_id'] }}">

                    <label>
                        {{ $t('Transfer amount (RM)', '转账金额（RM）') }}

                        <input type="number"
                            name="amount"
                            inputmode="decimal"
                            min="0.01"
                            max="{{ number_format(
                                $payment['remaining'] / 100,
                                2,
                                '.',
                                ''
                            ) }}"
                            step="0.01"
                            value="{{ number_format(
                                $payment['remaining'] / 100,
                                2,
                                '.',
                                ''
                            ) }}"
                            required>
                    </label>

                    <label>
                        {{ $t('Transfer date', '转账日期') }}

                        <input type="date"
                            name="transferred_on"
                            max="{{ now($organization->timezone)->toDateString() }}"
                            required>
                    </label>

                    <label>
                        {{ $t('Bank reference', '银行参考编号') }}

                        <input type="text"
                            name="reference"
                            maxlength="120"
                            autocomplete="off"
                            required>
                    </label>

                    <label>
                        {{ $t('Transfer receipt', '转账截图或收据') }}

                        <input type="file"
                            name="proof"
                            accept="image/jpeg,image/png,application/pdf"
                            required>
                    </label>

                    <p class="muted">
                        JPG / PNG / PDF · 10 MB
                    </p>

                    <div class="actions">
                        <button type="submit">
                            {{ $t('Submit payment proof', '提交付款凭证') }}
                        </button>
                    </div>
                </form>

            </details>
        @endif

    </div>

@endif
