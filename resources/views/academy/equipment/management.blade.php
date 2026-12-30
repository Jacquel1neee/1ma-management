@extends('layouts.management')

@section('title', 'Equipment | 1MA Digital')

@section('content')

@php
    $purchaseQuantity = array_sum(array_column($equipmentSummary, 'quantity'));

    $equipmentActions = [
        'paid' => ['ordered', 'Mark as ordered'],
        'ordered' => ['ready_for_collection', 'Mark as arrived'],
        'ready_for_collection' => ['collected', 'Confirm collection'],
    ];
@endphp

<style>
.eq-page {
    --eq-card: #fff;
    --eq-line: #e5e7eb;
    --eq-muted: #667085;
    --eq-soft: #f5f6f8;
    --eq-good: #08794e;
    --eq-good-bg: #e8f8ef;
    --eq-warn: #9a5700;
    --eq-warn-bg: #fff4df;
    display: grid;
    gap: 22px;
    min-width: 0;
    max-width: 1480px;
    margin: 0 auto;
    color: inherit;
}

html[data-theme="dark"] .eq-page {
    --eq-card: #191a1f;
    --eq-line: #32343d;
    --eq-muted: #a5a8b3;
    --eq-soft: #23252c;
    --eq-good: #6ee7b7;
    --eq-good-bg: #12352a;
    --eq-warn: #fcd38b;
    --eq-warn-bg: #3b2d18;
}

.eq-page * {
    box-sizing: border-box;
}

.eq-page h1,
.eq-page h2,
.eq-page h3,
.eq-page p {
    margin: 0;
}

.eq-head,
.eq-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
}

.eq-head h1 {
    font-size: clamp(26px, 3vw, 36px);
    line-height: 1.18;
    font-weight: 750;
    letter-spacing: -.8px;
}

.eq-page h2 {
    font-size: 19px;
    font-weight: 700;
}

.eq-muted {
    color: var(--eq-muted);
    font-size: 13px;
    line-height: 1.6;
}

.eq-head p {
    margin-top: 7px;
}

.eq-card {
    background: var(--eq-card);
    border: 1px solid var(--eq-line);
    border-radius: 18px;
    padding: 22px;
    min-width: 0;
}

.eq-metrics {
    display: grid;
    grid-template-columns: repeat(4, minmax(0,1fr));
    gap: 14px;
}

.eq-metric {
    display: grid;
    gap: 9px;
    text-decoration: none;
    color: inherit;
    transition: border-color .15s ease;
}

.eq-metric:hover {
    border-color: var(--brand);
}

.eq-metric strong {
    font-size: 32px;
    font-weight: 750;
    line-height: 1;
}

.eq-button {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    gap: 7px;
    padding: 11px 16px;
    min-height: 43px;
    border: 1px solid transparent;
    background: var(--brand);
    color: white;
    border-radius: 11px;
    cursor: pointer;
    text-decoration: none;
    font-size: 13px;
    line-height: 1.4;
    font-weight: 650;
}

.eq-button:hover {
    background: var(--brand-hover);
}

.eq-button.secondary {
    background: var(--eq-soft);
    border-color: var(--eq-line);
    color: inherit;
}

.eq-page a:focus-visible,
.eq-page button:focus-visible,
.eq-page summary:focus-visible {
    outline: 3px solid var(--brand);
    outline-offset: 3px;
}

.eq-list {
    display: grid;
    gap: 12px;
    min-width: 0;
}

.eq-summary-item {
    border-top: 1px solid var(--eq-line);
    padding: 17px 0;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 14px;
}

.eq-summary-item:first-child {
    margin-top: 15px;
}

.eq-summary-item:last-child {
    padding-bottom: 0;
}

.eq-summary-item strong,
.eq-order strong {
    overflow-wrap: anywhere;
}

.eq-qty {
    min-width: 60px;
    padding: 9px 13px;
    border-radius: 12px;
    font-size: 20px;
    font-weight: 750;
    text-align: center;
    color: var(--eq-good);
    background: var(--eq-good-bg);
}

.eq-badge {
    display: inline-flex;
    align-items: center;
    padding: 6px 11px;
    font-size: 12px;
    font-weight: 650;
    border-radius: 999px;
    background: var(--eq-soft);
    color: inherit;
}

.eq-badge.good {
    color: var(--eq-good);
    background: var(--eq-good-bg);
}

.eq-badge.wait {
    color: var(--eq-warn);
    background: var(--eq-warn-bg);
}

.eq-tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
    margin-top: 18px;
}

.eq-tabs a {
    border-radius: 9px;
    padding: 9px 13px;
    text-decoration: none;
    color: var(--eq-muted);
    font-size: 13px;
    font-weight: 600;
    border: 1px solid var(--eq-line);
}

.eq-tabs a[aria-current="page"] {
    background: var(--brand);
    color: white;
    border-color: var(--brand);
}

.eq-order {
    border: 1px solid var(--eq-line);
    border-radius: 14px;
    padding: 17px;
    min-width: 0;
    overflow-wrap: anywhere;
}

.eq-order summary {
    list-style: none;
    cursor: pointer;
}

.eq-order summary::-webkit-details-marker {
    display: none;
}

.eq-order[open] summary {
    padding-bottom: 16px;
    border-bottom: 1px solid var(--eq-line);
}

.eq-line {
    padding: 14px 0;
    border-bottom: 1px solid var(--eq-line);
}

.eq-order-actions {
    display: flex;
    gap: 12px;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    margin-top: 16px;
}

.eq-order-actions form {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
}

.eq-check {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
}

.eq-check input {
    width: 18px;
    height: 18px;
    accent-color: var(--brand);
}

.eq-empty {
    text-align: center;
    padding: 35px 10px;
    color: var(--eq-muted);
    font-size: 14px;
}

.eq-message {
    padding: 15px 18px;
    border-radius: 13px;
    font-size: 14px;
    background: var(--eq-good-bg);
    color: var(--eq-good);
}

.eq-message.error {
    background: var(--eq-warn-bg);
    color: var(--eq-warn);
}

@media(max-width: 950px) {
    .eq-metrics {
        grid-template-columns: repeat(2,minmax(0,1fr));
    }
}

@media(max-width: 600px) {
    .eq-page {
        gap: 15px;
    }

    .eq-card {
        padding: 15px;
        border-radius: 15px;
    }

    .eq-order {
        padding: 13px;
    }

    .eq-metrics {
        gap: 10px;
    }

    .eq-metric strong {
        font-size: 27px;
    }

    .eq-tabs a {
        font-size: 12px;
        padding: 9px 10px;
    }

    .eq-order-actions,
    .eq-order-actions form {
        width: 100%;
        align-items: stretch;
        flex-direction: column;
    }

    .eq-order-actions .eq-button {
        width: 100%;
    }
}
</style>

<div class="eq-page">

    <header class="eq-head">
        <div>
            <h1 data-en="Equipment" data-zh="装备管理">
                Equipment
            </h1>

            <p class="eq-muted"
               data-en="Manage purchases, payments and student collections."
               data-zh="管理装备代购、付款和学生领取记录。">
                Manage purchases, payments and student collections.
            </p>
        </div>

        <a class="eq-button secondary"
           href="{{ route('academy.payments.index') }}"
           data-en="Review payments"
           data-zh="审核付款">
            Review payments
        </a>

        <a class="eq-button"
           href="{{ route('academy.equipment.catalog') }}"
           data-en="Product catalog"
           data-zh="商品管理">
            Product catalog
        </a>
    </header>

    @if(session('equipment_success'))
        <div class="eq-message" role="status">
            {{ session('equipment_success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="eq-message error" role="alert">
            @foreach($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <section class="eq-metrics" aria-label="Equipment overview">

        @foreach([
            ['pending_payment', 'Awaiting payment', '待付款'],
            ['paid', 'To purchase', '待代购'],
            ['ordered', 'Ordered', '已订购'],
            ['ready_for_collection', 'Ready for collection', '待领取'],
        ] as [$state, $label, $zh])

            <a class="eq-card eq-metric"
               href="{{ route('academy.equipment.index', ['status' => $state]) }}">

                <span class="eq-muted"
                      data-en="{{ $label }}"
                      data-zh="{{ $zh }}">
                    {{ $label }}
                </span>

                <strong>
                    {{ number_format((int) ($equipmentMetrics[$state] ?? 0)) }}
                </strong>

                <span class="eq-muted"
                      data-en="Orders"
                      data-zh="订单">
                    Orders
                </span>
            </a>

        @endforeach
    </section>

    <section class="eq-card">

        <div class="eq-row">
            <div>
                <h2 data-en="Purchase list" data-zh="代购清单">
                    Purchase list
                </h2>

                <p class="eq-muted"
                   data-en="Only fully paid orders are included."
                   data-zh="只统计已核实全额到账的订单。">
                    Only fully paid orders are included.
                </p>
            </div>

            <span class="eq-badge good">
                {{ number_format($purchaseQuantity) }}
                <span style="margin-left:5px"
                      data-en="items"
                      data-zh="件">
                    items
                </span>
            </span>
        </div>

        @forelse($equipmentSummary as $line)
            <div class="eq-summary-item">

                <div>
                    <strong>{{ $line['product_name'] }}</strong>

                    <div class="eq-muted">
                        {{ $line['variant_name'] }}
                    </div>

                    <div class="eq-muted">
                        {{ $line['sku'] }}

                        @if($line['size'])
                            · {{ $line['size'] }}
                        @endif

                        @if($line['color'])
                            · {{ $line['color'] }}
                        @endif
                    </div>
                </div>

                <div class="eq-qty">
                    × {{ $line['quantity'] }}
                </div>

            </div>
        @empty
            <div class="eq-empty"
                 data-en="No paid items waiting for purchase."
                 data-zh="目前没有需要代购的已付款装备。">
                No paid items waiting for purchase.
            </div>
        @endforelse

    </section>

    <section class="eq-card">

        <div class="eq-row">
            <h2 data-en="Student orders" data-zh="学生订单">
                Student orders
            </h2>

            <span class="eq-muted">
                {{ number_format($equipmentOrders->total()) }}
                <span data-en="orders" data-zh="张订单">orders</span>
            </span>
        </div>

        <nav class="eq-tabs" aria-label="Order status">

            @foreach(['all' => 'All orders'] + $equipmentStates as $key => $label)
                <a href="{{ route('academy.equipment.index', ['status' => $key]) }}"
                   @if($equipmentFilter === $key) aria-current="page" @endif>
                    {{ $label }}
                </a>
            @endforeach

        </nav>

        <div class="eq-list" style="margin-top:18px">

        @forelse($equipmentOrders as $order)

            @php
                $proofPending = $order->invoice_id
                    && in_array(
                        (int) $order->invoice_id,
                        $pendingEquipmentInvoices,
                        true
                    );

                $displayStatus = $proofPending
                    ? 'Payment under review'
                    : ($order->invoice_status === 'partial'
                        ? 'Partially paid'
                        : ($equipmentStates[$order->status] ?? 'Unknown'));

                $badge = in_array(
                    $order->status,
                    ['paid', 'ready_for_collection', 'collected'],
                    true
                ) ? 'good' : ($order->status === 'pending_payment' ? 'wait' : '');
            @endphp

            <details class="eq-order">

                <summary>
                    <div class="eq-row">

                        <div>
                            <strong>{{ $order->student_name }}</strong>

                            <div class="eq-muted">
                                {{ $order->student_code }} · #{{ $order->id }}
                            </div>

                            <div class="eq-muted">
                                {{ $order->total_quantity }} items
                                · View order details
                            </div>
                        </div>

                        <div class="eq-row">
                            <strong>
                                RM {{ number_format($order->total_minor / 100, 2) }}
                            </strong>

                            <span class="eq-badge {{ $badge }}">
                                {{ $displayStatus }}
                            </span>

                            <span aria-hidden="true">⌄</span>
                        </div>

                    </div>
                </summary>

                @foreach($equipmentItems->get($order->id, collect()) as $item)
                    <div class="eq-line eq-row">

                        <div>
                            <strong>{{ $item->product_name }}</strong>

                            <div class="eq-muted">
                                {{ $item->variant_name }}
                                · {{ $item->sku }}

                                @if($item->size)
                                    · {{ $item->size }}
                                @endif

                                @if($item->color)
                                    · {{ $item->color }}
                                @endif
                            </div>

                            <div class="eq-muted">
                                {{ $item->quantity }}
                                × RM {{ number_format($item->unit_price_minor / 100, 2) }}
                            </div>
                        </div>

                        <strong>
                            RM {{ number_format($item->line_total_minor / 100, 2) }}
                        </strong>

                    </div>
                @endforeach

                <div class="eq-row" style="margin-top:14px">
                    <div class="eq-muted">
                        {{ $order->invoice_number ?? 'Invoice not issued' }}
                    </div>

                    <strong>
                        RM {{ number_format($order->total_minor / 100, 2) }}
                    </strong>
                </div>

                <div class="eq-order-actions">

                    @if($order->status === 'pending_payment' && !$order->invoice_id)

                        <form method="POST"
                              action="{{ route('academy.equipment.invoice', $order->id) }}">
                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $equipmentOrganizationId }}">

                            <button class="eq-button"
                                    type="submit"
                                    data-en="Issue invoice"
                                    data-zh="开具账单">
                                Issue invoice
                            </button>
                        </form>

                    @elseif($order->status === 'pending_payment' && $proofPending)

                        <a class="eq-button secondary"
                           href="{{ route('academy.payments.index') }}">
                            Review payment
                        </a>

                    @elseif($order->status === 'pending_payment' && $order->invoice_id)

                        <a class="eq-button secondary"
                           href="{{ route('academy.payments.authorizations.index') }}">
                            Manage payment authorization
                        </a>

                    @elseif(isset($equipmentActions[$order->status]))

                        @php
                            [$target, $actionLabel] =
                                $equipmentActions[$order->status];
                        @endphp

                        <form method="POST"
                              action="{{ route('academy.equipment.advance', $order->id) }}">

                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $equipmentOrganizationId }}">

                            <input type="hidden"
                                   name="target"
                                   value="{{ $target }}">

                            <label class="eq-check">
                                <input type="checkbox"
                                       name="confirmation"
                                       value="1"
                                       required>

                                <span>
                                    {{ match($target) {
                                        'ordered' => 'I have placed this purchase.',
                                        'ready_for_collection' => 'All items have arrived.',
                                        'collected' => 'All items have been handed over.',
                                    } }}
                                </span>
                            </label>

                            <button class="eq-button" type="submit">
                                {{ $actionLabel }}
                            </button>

                        </form>

                    @endif

                </div>

            </details>

        @empty

            <div class="eq-empty"
                 data-en="No equipment orders in this section."
                 data-zh="这个分类目前没有装备订单。">
                No equipment orders in this section.
            </div>

        @endforelse

        </div>

        @if($equipmentOrders->hasPages())
            <div style="margin-top:22px">
                {{ $equipmentOrders->links() }}
            </div>
        @endif

    </section>

</div>

@endsection
