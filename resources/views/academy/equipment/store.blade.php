@extends('layouts.member')

@section('title', 'Equipment Store | 1MA Digital')

@section('content')

<style>
.es {
    --es-card:#fff;
    --es-line:#e4e6eb;
    --es-muted:#667085;
    --es-soft:#f5f6f8;
    --es-green:#08794e;
    --es-greenbg:#e7f7ee;
    width:100%;
    min-width:0;
    display:grid;
    gap:18px;
    color:inherit;
}
html[data-theme="dark"] .es {
    --es-card:#191a1f;
    --es-line:#353741;
    --es-muted:#aaaebb;
    --es-soft:#252731;
    --es-green:#6ee7b7;
    --es-greenbg:#12352a;
}
.es * {box-sizing:border-box}
.es h1,.es h2,.es h3,.es p {margin:0}
.es h1 {font-size:28px;font-weight:750;letter-spacing:-.7px}
.es h2 {font-size:18px;font-weight:700}
.es h3 {font-size:16px;font-weight:700;overflow-wrap:anywhere}
.es .muted {font-size:13px;line-height:1.6;color:var(--es-muted)}
.es .panel {background:var(--es-card);border:1px solid var(--es-line);border-radius:17px;padding:17px;min-width:0}
.es .row {display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.es .stack {display:grid;gap:15px;min-width:0}
.es .products {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,270px),1fr));gap:15px}
.es .picture {display:flex;align-items:center;justify-content:center;width:100%;aspect-ratio:4/3;background:var(--es-soft);border-radius:13px;overflow:hidden}
.es .picture img {width:100%;height:100%;object-fit:contain}
.es .option {display:grid;grid-template-columns:minmax(0,1fr) 76px;gap:12px;align-items:center;padding-top:13px;border-top:1px solid var(--es-line);overflow-wrap:anywhere}
.es .option strong {font-size:14px}
.es input[type=number],.es select {
    color:inherit;
    font:inherit;
    border:1px solid var(--es-line);
    border-radius:10px;
    background:var(--es-soft);
    padding:11px;
    width:100%;
    min-width:0;
    font-size:16px;
}
.es .button {
    display:flex;
    justify-content:center;
    align-items:center;
    padding:13px 16px;
    min-height:46px;
    width:100%;
    border:0;
    border-radius:12px;
    font-size:14px;
    font-weight:650;
    cursor:pointer;
    background:var(--brand,#d7192c);
    color:#fff;
    text-decoration:none;
}
.es .secondary {background:var(--es-soft);color:inherit;border:1px solid var(--es-line)}
.es .notice {background:var(--es-greenbg);color:var(--es-green);padding:14px;border-radius:12px}
.es .error {background:#fff2e1;color:#92400e;padding:14px;border-radius:12px}
.es .line {padding:13px 0;border-bottom:1px solid var(--es-line);overflow-wrap:anywhere}
.es .check {display:flex;align-items:flex-start;gap:9px;font-size:13px;line-height:1.6}
.es .check input {width:18px;height:18px;flex-shrink:0;accent-color:var(--brand,#d7192c)}
.es summary {cursor:pointer;font-weight:600}
.es .badge {padding:6px 10px;border-radius:999px;font-size:12px;background:var(--es-soft)}
.es .empty {text-align:center;color:var(--es-muted);font-size:14px;padding:24px 8px}
.es .total {font-size:22px;font-weight:750}
.es :focus-visible {outline:3px solid var(--brand,#d7192c);outline-offset:3px}
.es a {color:inherit}
.es a.button:not(.secondary) {color:#fff}
@media(max-width:500px){
    .es .panel {padding:14px}
    .es h1 {font-size:25px}
    .es .option {grid-template-columns:minmax(0,1fr) 70px}
}
</style>

<div class="es">

    <header class="stack">
        <div class="row">
            <h1 data-en="Equipment Store" data-zh="装备商城">
                Equipment Store
            </h1>

            <a href="{{ route('member.dashboard') }}"
               data-en="Back"
               data-zh="返回">
                ← Back
            </a>
        </div>

        <p class="muted"
           data-en="Choose your equipment. Your academy will arrange the purchase."
           data-zh="选择所需装备，道馆将为您安排代购。">
            Choose your equipment. Your academy will arrange the purchase.
        </p>

        <a class="button secondary" href="#my-orders">
            My orders / 我的订单
        </a>
    </header>

    @if(session('store_success'))
        <div class="notice" role="status">
            {{ session('store_success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="error" role="alert">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    @if($storeChildren->isEmpty())

        <div class="panel empty">
            No active linked students are available.
        </div>

    @elseif($storeReview)

        <section class="panel stack">

            <h2>Review your order / 确认订单</h2>

            <div>
                <p class="muted">Student / 学生</p>
                <strong>
                    {{ $storeChildren->get($storeReview['student_id'])['name'] }}
                </strong>
            </div>

            @foreach($storeReview['summary']['items'] as $item)

                <div class="line">

                    <strong>{{ $item['product_name'] }}</strong>

                    <p class="muted">
                        {{ $item['variant_name'] }}

                        @if($item['size'])
                            · {{ $item['size'] }}
                        @endif

                        @if($item['color'])
                            · {{ $item['color'] }}
                        @endif
                    </p>

                    <div class="row">
                        <span class="muted">
                            {{ $item['quantity'] }}
                            × RM {{ number_format($item['unit_price_minor']/100,2) }}
                        </span>

                        <strong>
                            RM {{ number_format($item['line_total_minor']/100,2) }}
                        </strong>
                    </div>

                </div>

            @endforeach

            <div class="row">
                <strong>Total / 总额</strong>

                <span class="total">
                    RM {{ number_format($storeReview['summary']['total_minor']/100,2) }}
                </span>
            </div>

            <p class="muted">
                Payment instructions will be available after your academy issues the invoice.
            </p>

            <form class="stack"
                  method="POST"
                  action="{{ route('academy.equipment.store.place') }}">

                @csrf

                <input type="hidden"
                       name="organization_id"
                       value="{{ $storeOrg }}">

                <input type="hidden"
                       name="request_key"
                       value="{{ $storeReview['request_key'] }}">

                <label class="check">
                    <input type="checkbox"
                           name="confirmation"
                           value="1"
                           required>

                    <span>
                        I have checked the student, sizes, quantities and total price.
                    </span>
                </label>

                <button class="button" type="submit">
                    Confirm order / 确认下单
                </button>

                <a class="button secondary"
                   href="{{ route('academy.equipment.store') }}">
                    Return to store
                </a>
            </form>

        </section>

    @else


        <style>
            .equipment-cart-actions {
                display:flex;
                align-items:center;
                flex-wrap:wrap;
                gap:12px;
                margin:12px 0 20px;
            }

            .equipment-saved-cart {
                margin-bottom:24px;
                border:1px solid rgba(148,163,184,.28);
                border-radius:20px;
                padding:clamp(16px,3vw,28px);
            }

            .equipment-cart-heading {
                display:flex;
                justify-content:space-between;
                align-items:center;
                gap:16px;
                flex-wrap:wrap;
            }

            .equipment-cart-heading h2 {
                margin:0;
                font-size:1.25rem;
                font-weight:750;
            }

            .equipment-cart-count {
                display:inline-flex;
                border-radius:100px;
                background:rgba(220,38,38,.10);
                padding:7px 13px;
                font-size:.85rem;
                font-weight:700;
            }

            .equipment-cart-item {
                display:grid;
                grid-template-columns:minmax(0,1fr) 100px 115px;
                gap:16px;
                align-items:center;
                padding:18px 0;
                border-bottom:1px solid rgba(148,163,184,.20);
            }

            .equipment-cart-item strong {
                overflow-wrap:anywhere;
            }

            .equipment-cart-item input {
                width:100%;
                min-height:44px;
                padding:10px;
                border-radius:10px;
                border:1px solid rgba(148,163,184,.45);
                color:inherit;
                background:transparent;
            }

            .equipment-cart-money {
                font-variant-numeric:tabular-nums;
                text-align:right;
                font-weight:700;
            }

            .equipment-cart-total {
                display:flex;
                justify-content:space-between;
                align-items:center;
                gap:16px;
                padding:20px 0 8px;
                font-size:1.15rem;
                font-weight:750;
            }

            .equipment-cart-clear {
                color:#dc2626;
                background:transparent;
                border:0;
                cursor:pointer;
                padding:10px 0;
                font-weight:600;
            }

            @media(max-width:600px) {
                .equipment-cart-item {
                    grid-template-columns:minmax(0,1fr) 86px;
                    gap:10px;
                }

                .equipment-cart-money {
                    grid-column:1/-1;
                    text-align:left;
                }

                .equipment-cart-actions .button {
                    flex:1 1 140px;
                    text-align:center;
                }
            }
        </style>

        @if($storeSavedCart)

            <section class="panel equipment-saved-cart"
                     id="shopping-cart">

                <div class="equipment-cart-heading">
                    <h2>Shopping Cart / 购物车</h2>

                    <span class="equipment-cart-count">
                        {{ $storeSavedCart['total_quantity'] }} items
                    </span>
                </div>

                <p class="muted">
                    {{ $storeChildren->get($storeSavedCart['student_id'])['name'] }}
                    · Saved for this session, up to 2 hours
                </p>

                <form method="POST"
                      action="{{ route('academy.equipment.store.preview') }}">

                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $storeOrg }}">

                    <input type="hidden"
                           name="student_id"
                           value="{{ $storeSavedCart['student_id'] }}">

                    @foreach($storeSavedCart['items'] as $savedItem)

                        <div class="equipment-cart-item">

                            <div>
                                <strong>
                                    {{ $savedItem['product_name'] }}
                                </strong>

                                <p class="muted">
                                    {{ $savedItem['variant_name'] }}

                                    @if($savedItem['size'])
                                        · {{ $savedItem['size'] }}
                                    @endif

                                    @if($savedItem['color'])
                                        · {{ $savedItem['color'] }}
                                    @endif
                                </p>

                                <small class="muted">
                                    RM {{ number_format($savedItem['unit_price_minor']/100, 2) }}
                                    each
                                </small>
                            </div>

                            <label>
                                <small class="muted">Quantity</small>

                                <input type="number"
                                       inputmode="numeric"
                                       min="0"
                                       max="999"
                                       required
                                       name="quantities[{{ $savedItem['variant_id'] }}]"
                                       value="{{ $savedItem['quantity'] }}"
                                       aria-label="{{ $savedItem['product_name'] }} quantity">
                            </label>

                            <span class="equipment-cart-money">
                                RM {{ number_format($savedItem['line_total_minor']/100, 2) }}
                            </span>

                        </div>

                    @endforeach

                    <div class="equipment-cart-total">
                        <span>Estimated total</span>

                        <span>
                            RM {{ number_format($storeSavedCart['total_minor']/100, 2) }}
                        </span>
                    </div>

                    <p class="muted">
                        Set quantity to 0 to remove an item.
                        Prices are checked again before checkout.
                    </p>

                    <div class="equipment-cart-actions">

                        <button class="button"
                                type="submit"
                                name="intent"
                                value="review">
                            Review order / 确认订单
                        </button>

                        <button class="button secondary"
                                type="submit"
                                name="intent"
                                value="save">
                            Update cart / 更新购物车
                        </button>

                    </div>

                </form>

                <form method="POST"
                      action="{{ route('academy.equipment.store.preview') }}">

                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $storeOrg }}">

                    <input type="hidden"
                           name="student_id"
                           value="{{ $storeSavedCart['student_id'] }}">

                    <button class="equipment-cart-clear"
                            type="submit"
                            name="intent"
                            value="clear">
                        Clear cart / 清空购物车
                    </button>

                    <small class="muted">
                        Clear the cart to select another student.
                    </small>

                </form>

            </section>

        @endif

        <form class="stack"
              method="POST"
              action="{{ route('academy.equipment.store.preview') }}">

            @csrf

            <input type="hidden"
                   name="organization_id"
                   value="{{ $storeOrg }}">

            <section class="panel stack">
                <h2>Select student / 选择学生</h2>

                @if($storeSavedCart)
                    <input type="hidden"
                           name="student_id"
                           value="{{ $storeSavedCart['student_id'] }}">
                @endif

                <select name="student_id"
                        @disabled($storeSavedCart !== null)
                        aria-label="Selected student"
                        required>

                    @if($storeChildren->count() > 1)
                        <option value="">Choose a student</option>
                    @endif

                    @foreach($storeChildren as $student)
                        <option value="{{ $student['id'] }}"
                                @selected(
                                    (int)($storeSavedCart['student_id'] ?? old('student_id'))
                                    === (int)$student['id']
                                )>
                            {{ $student['name'] }} · {{ $student['code'] }}
                        </option>
                    @endforeach
                </select>
            </section>

            <div class="row">
                <h2>Products / 商品</h2>

                <span class="muted">
                    {{ $storeProducts->total() }} products
                </span>
            </div>

            <section class="products">

                @forelse($storeProducts as $product)

                    <article class="panel stack">

                        <div class="picture">
                            @if($product->has_image)
                                <img src="{{ route('academy.equipment.store.image',$product->id) }}"
                                     alt="{{ $product->name }}"
                                     loading="lazy">
                            @else
                                <span class="muted">
                                    {{ $product->category_name }}
                                </span>
                            @endif
                        </div>

                        <div>
                            <p class="muted">{{ $product->category_name }}</p>

                            <h3>{{ $product->name }}</h3>

                            @if($product->name_zh)
                                <p class="muted">{{ $product->name_zh }}</p>
                            @endif
                        </div>

                        @if($product->description || $product->description_zh)
                            <details>
                                <summary>Product details</summary>

                                <p class="muted" style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $product->description }}</p>

                                <p class="muted" style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $product->description_zh }}</p>
                            </details>
                        @endif

                        @foreach($storeVariants->get($product->id,collect()) as $option)

                            <div class="option">

                                <div>
                                    <strong>{{ $option->name }}</strong>

                                    <p class="muted">
                                        {{ $option->size }}
                                        {{ $option->color }}
                                    </p>

                                    <strong>
                                        RM {{ number_format($option->price_minor/100,2) }}
                                    </strong>
                                </div>

                                <label>
                                    <span class="muted">Qty</span>

                                    <input type="number"
                                           name="quantities[{{ $option->id }}]"
                                           min="0"
                                           max="999"
                                           step="1"
                                           value="{{ (int)($storeSavedCart['quantities'][$option->id] ?? 0) }}"
                                           aria-label="{{ $product->name }} {{ $option->name }} quantity">
                                </label>

                            </div>

                        @endforeach

                    </article>

                @empty

                    <div class="panel empty">
                        No equipment is currently available.
                    </div>

                @endforelse

            </section>

            @if($storeProducts->isNotEmpty())

                <section class="panel stack">

                    <p class="muted">
                        Enter quantities above. You can review your total before confirming.
                    </p>

                    <button class="button" type="submit">
                        Review cart / 查看购物车
                    </button>

                </section>

            @endif


            <div class="equipment-cart-actions">

                <button class="button secondary"
                        type="submit"
                        name="intent"
                        value="save">
                    Save cart / 保存购物车
                </button>

                @if($storeProducts->onFirstPage() === false)
                    <button type="submit"
                            class="button secondary"
                            name="go_page"
                            value="{{ $storeProducts->currentPage() - 1 }}">
                        ← Previous
                    </button>
                @endif

                @if($storeProducts->hasPages())
                    <span class="muted">
                        {{ $storeProducts->currentPage() }}
                        / {{ $storeProducts->lastPage() }}
                    </span>
                @endif

                @if($storeProducts->hasMorePages())
                    <button type="submit"
                            class="button secondary"
                            name="go_page"
                            value="{{ $storeProducts->currentPage() + 1 }}">
                        Next →
                    </button>
                @endif

            </div>

</form>



    @endif

    <section class="panel stack" id="my-orders">

        <h2>My orders / 我的订单</h2>

        @forelse($storeOrders as $order)

            <details class="line">

                <summary>
                    <div class="row">
                        <strong>
                            #{{ $order->id }}
                            · {{ $storeChildren->get($order->student_id)['name'] }}
                        </strong>

                        <strong>
                            RM {{ number_format($order->total_minor/100,2) }}
                        </strong>
                    </div>

                    <div style="margin-top:9px">
                        <span class="badge">
                            {{ match($order->status) {
                                'pending_payment' => match(
                                    $equipmentPaymentStates[$order->id]['status'] ?? null
                                ) {
                                    'pending' => 'Payment under review',
                                    'partial' => 'Partially paid',
                                    'disputed' => 'Payment needs attention',
                                    'awaiting_authorization' => 'Awaiting payment authorization',
                                    'unavailable' => 'Payment unavailable',
                                    default => $order->invoice_id
                                        ? 'Awaiting payment'
                                        : 'Awaiting invoice',
                                },
                                'payment_submitted' => 'Payment under review',
                                'paid' => 'Payment confirmed',
                                'ordered' => 'Ordered by academy',
                                'ready_for_collection' => 'Ready for collection',
                                'collected' => 'Collected',
                                'cancelled' => 'Cancelled',
                                default => 'Processing',
                            } }}
                        </span>
                    </div>
                </summary>

                @foreach($storeOrderItems->get($order->id,collect()) as $item)

                    <div class="line">
                        <strong>{{ $item->product_name }}</strong>

                        <p class="muted">
                            {{ $item->variant_name }}
                            · {{ $item->size }}
                            {{ $item->color }}
                        </p>

                        <div class="row">
                            <span>× {{ $item->quantity }}</span>

                            <strong>
                                RM {{ number_format($item->line_total_minor/100,2) }}
                            </strong>
                        </div>
                    </div>

                @endforeach


                @include('academy.equipment.payment-panel')

                @if(in_array($order->status, [
                    'paid',
                    'ordered',
                    'ready_for_collection',
                    'collected',
                ], true))

                    @php
                        $trackingSteps = [
                            'paid' => ['Payment confirmed', '已付款'],
                            'ordered' => ['Ordered by academy', '道馆已订购'],
                            'ready_for_collection' => ['Ready for collection', '可以领取'],
                            'collected' => ['Collected', '已领取'],
                        ];

                        $currentStep = array_search(
                            $order->status,
                            array_keys($trackingSteps),
                            true
                        );
                    @endphp

                    <section style="margin-top:20px"
                             data-ui="equipment-order-tracking">

                        <strong>Order progress / 订单进度</strong>

                        <div style="display:grid;gap:14px;margin-top:16px">

                            @foreach($trackingSteps as $step => $labels)

                                <div style="display:flex;align-items:center;gap:12px">

                                    <span style="width:28px;height:28px;border-radius:50%;display:grid;place-items:center;flex-shrink:0;font-size:13px;background:{{ $loop->index <= $currentStep ? 'var(--es-greenbg)' : 'var(--es-soft)' }};color:{{ $loop->index <= $currentStep ? 'var(--es-green)' : 'var(--es-muted)' }}">
                                        {{ $loop->index <= $currentStep ? '✓' : $loop->iteration }}
                                    </span>

                                    <span style="font-size:14px;{{ $loop->index === $currentStep ? 'font-weight:700' : '' }}">
                                        {{ $labels[0] }} / {{ $labels[1] }}
                                    </span>

                                </div>

                            @endforeach

                        </div>

                    </section>

                @endif


                @if($order->status === 'pending_payment' && !$order->invoice_id)

                    <form method="POST"
                          class="stack"
                          style="margin-top:15px"
                          action="{{ route('academy.equipment.store.cancel',$order->id) }}">

                        @csrf

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $storeOrg }}">

                        <label class="check">
                            <input type="checkbox"
                                   name="confirmation"
                                   value="1"
                                   required>

                            I want to cancel this order.
                        </label>

                        <button type="submit" class="button secondary">
                            Cancel order / 取消订单
                        </button>

                    </form>

                @endif

            </details>

        @empty

            <p class="empty">No orders yet.</p>

        @endforelse

        @if($storeOrders->hasPages())
            {{ $storeOrders->links() }}
        @endif

    </section>

</div>

@endsection
