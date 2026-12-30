@extends('layouts.management')

@section('title', 'Product Catalog | 1MA Digital')

@section('content')

<style>
.ec {
    --ec-card:#fff;
    --ec-soft:#f5f6f8;
    --ec-line:#e4e6eb;
    --ec-muted:#667085;
    --ec-green:#08794e;
    --ec-green-bg:#e7f7ee;
    display:grid;
    gap:20px;
    min-width:0;
    max-width:1480px;
    margin:auto;
}
html[data-theme="dark"] .ec {
    --ec-card:#191a1f;
    --ec-soft:#23252c;
    --ec-line:#343640;
    --ec-muted:#a8aab6;
    --ec-green:#6ee7b7;
    --ec-green-bg:#12352a;
}
.ec * {box-sizing:border-box}
.ec h1,.ec h2,.ec h3,.ec p {margin:0}
.ec h1 {font-size:clamp(26px,3vw,36px);font-weight:750;letter-spacing:-.8px}
.ec h2 {font-size:19px;font-weight:700}
.ec h3 {font-size:17px;font-weight:700;overflow-wrap:anywhere}
.ec .muted {font-size:13px;line-height:1.6;color:var(--ec-muted)}
.ec .row {display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.ec .panel {background:var(--ec-card);border:1px solid var(--ec-line);border-radius:18px;padding:20px;min-width:0}
.ec .metrics {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.ec .metric {display:grid;gap:8px;text-decoration:none;color:inherit}
.ec .metric strong {font-size:30px;font-weight:750}
.ec .grid {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-items:start}
.ec .fields {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.ec .wide {grid-column:1/-1}
.ec label {display:grid;gap:6px;font-size:13px;font-weight:600;min-width:0}
.ec input:not([type=checkbox]),.ec select,.ec textarea {
    width:100%;
    min-width:0;
    padding:11px 12px;
    background:var(--ec-soft);
    border:1px solid var(--ec-line);
    border-radius:10px;
    color:inherit;
    font:inherit;
    font-size:14px;
}
.ec input[type=file] {font-size:12px!important}
.ec textarea {resize:vertical;min-height:90px}
.ec button,.ec .btn {
    display:inline-flex;
    justify-content:center;
    align-items:center;
    min-height:42px;
    padding:10px 16px;
    border:1px solid transparent;
    border-radius:11px;
    background:var(--brand);
    color:white;
    font-size:13px;
    font-weight:650;
    text-decoration:none;
    cursor:pointer;
}
.ec button:hover,.ec .btn:hover {filter:brightness(.94)}
.ec .secondary {background:var(--ec-soft);color:inherit;border-color:var(--ec-line)}
.ec .danger {background:transparent;color:#dc3545;border-color:#dc3545}
.ec details summary {cursor:pointer;font-weight:650;font-size:15px;overflow-wrap:anywhere}
.ec details[open]>summary {margin-bottom:16px}
.ec .photo {
    width:100%;
    aspect-ratio:16/10;
    background:var(--ec-soft);
    border-radius:13px;
    display:flex;
    align-items:center;
    justify-content:center;
    margin-bottom:16px;
    overflow:hidden;
}
.ec .photo img {width:100%;height:100%;object-fit:contain}
.ec .badge {padding:5px 10px;border-radius:999px;background:var(--ec-soft);font-size:12px;font-weight:650}
.ec .published {background:var(--ec-green-bg);color:var(--ec-green)}
.ec .section {margin-top:16px;padding-top:16px;border-top:1px solid var(--ec-line)}
.ec .option {display:grid;gap:11px;margin-top:12px;background:var(--ec-soft);border-radius:12px;padding:14px;overflow-wrap:anywhere}
.ec .price {display:flex;gap:9px;align-items:center;flex-wrap:wrap}
.ec .price input {max-width:160px;background:var(--ec-card)!important}
.ec .notice {padding:15px;border-radius:12px;background:var(--ec-green-bg);color:var(--ec-green)}
.ec .error {padding:15px;border-radius:12px;background:#fff2e1;color:#92400e}
.ec .empty {padding:35px 10px;text-align:center;color:var(--ec-muted)}
.ec .check {display:flex;align-items:flex-start;gap:8px;font-weight:400;line-height:1.5}
.ec .check input {accent-color:var(--brand);width:17px;height:17px;flex-shrink:0}
.ec :focus-visible {outline:3px solid var(--brand);outline-offset:3px}
@media(max-width:950px){
    .ec .grid {grid-template-columns:1fr}
}
@media(max-width:600px){
    .ec {gap:14px}
    .ec .panel {padding:15px;border-radius:15px}
    .ec .metrics {gap:8px}
    .ec .metric {padding:12px}
    .ec .metric strong {font-size:24px}
    .ec .metric .muted {font-size:11px}
    .ec .fields {grid-template-columns:1fr}
    .ec .price input {max-width:100%}
    .ec .price button {width:100%}
}
</style>

<div class="ec">

    <header class="row">
        <div>
            <h1 data-en="Product catalog" data-zh="商品管理">
                Product catalog
            </h1>

            <p class="muted"
               data-en="Manage equipment, product options and selling prices."
               data-zh="管理装备、尺寸、颜色及固定售价。">
                Manage equipment, product options and selling prices.
            </p>
        </div>

        @if(config('equipment.preorders_enabled') && config('equipment.finance_enabled'))
            <a class="btn secondary"
               href="{{ route('academy.equipment.index') }}"
               data-en="View orders"
               data-zh="查看订单">
                View orders
            </a>
        @endif
    </header>

    @if(session('catalog_success'))
        <div class="notice" role="status">
            {{ session('catalog_success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="error" role="alert">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <section class="metrics">

        @foreach([
            ['draft','Draft','草稿'],
            ['published','Published','已上架'],
            ['archived','Archived','已归档'],
        ] as [$state,$label,$zh])

            <a class="panel metric"
               href="{{ route('academy.equipment.catalog',['status'=>$state]) }}">

                <span class="muted"
                      data-en="{{ $label }}"
                      data-zh="{{ $zh }}">
                    {{ $label }}
                </span>

                <strong>{{ $catalogCounts[$state] ?? 0 }}</strong>

            </a>

        @endforeach

    </section>

    <div class="grid">

        <details class="panel" @if($catalogCategories->isEmpty()) open @endif>
            <summary data-en="+ Add category" data-zh="+ 新增分类">
                + Add category
            </summary>

            <form class="fields"
                  method="POST"
                  action="{{ route('academy.equipment.category') }}">

                @csrf

                <input type="hidden"
                       name="organization_id"
                       value="{{ $catalogOrg }}">

                <label>
                    Category name
                    <input name="name"
                           maxlength="120"
                           placeholder="Dobok"
                           required>
                </label>

                <label>
                    中文名称
                    <input name="name_zh"
                           maxlength="120"
                           placeholder="道服">
                </label>

                <label class="wide">
                    Category code
                    <input name="code"
                           maxlength="64"
                           placeholder="DOBOK"
                           required>
                </label>

                <button type="submit" class="wide">
                    Create category
                </button>
            </form>
        </details>

        <details class="panel">
            <summary data-en="+ Add product" data-zh="+ 新增商品">
                + Add product
            </summary>

            @if($catalogCategories->isEmpty())
                <p class="muted">Create a category first.</p>
            @else
                <form class="fields"
                      method="POST"
                      action="{{ route('academy.equipment.product') }}">

                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $catalogOrg }}">

                    <label class="wide">
                        Category
                        <select name="category_id" required>
                            @foreach($catalogCategories as $category)
                                <option value="{{ $category->id }}">
                                    {{ $category->name }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        Product name
                        <input name="name"
                               maxlength="180"
                               placeholder="GTF Training Dobok"
                               required>
                    </label>

                    <label>
                        中文名称
                        <input name="name_zh"
                               maxlength="180"
                               placeholder="GTF 训练道服">
                    </label>

                    <label class="wide">
                        Description
                        <textarea name="description"
                                  maxlength="5000"></textarea>
                    </label>

                    <label class="wide">
                        中文介绍
                        <textarea name="description_zh"
                                  maxlength="5000"></textarea>
                    </label>

                    <button class="wide" type="submit">
                        Create product draft
                    </button>
                </form>
            @endif
        </details>

    </div>

    <form class="panel row"
          method="GET"
          action="{{ route('academy.equipment.catalog') }}">

        <label style="flex:1;min-width:150px">
            Search products
            <input name="q"
                   value="{{ $catalogSearch }}"
                   placeholder="Search by product name"
                   maxlength="100">
        </label>

        <label>
            Status
            <select name="status">
                @foreach(['all','draft','published','archived'] as $state)
                    <option value="{{ $state }}"
                            @selected($catalogStatus === $state)>
                        {{ ucfirst($state) }}
                    </option>
                @endforeach
            </select>
        </label>

        <button type="submit">Search</button>

        <a class="btn secondary"
           href="{{ route('academy.equipment.catalog') }}">
            Reset
        </a>

    </form>

    <section class="grid">

        @forelse($catalogProducts as $product)

            @php
                $options = $catalogVariants->get($product->id, collect());
            @endphp

            <article class="panel">

                <div class="photo">
                    @if($product->has_image)
                        <img src="{{ route('academy.equipment.image',$product->id) }}"
                             alt="{{ $product->name }}"
                             loading="lazy">
                    @else
                        <div class="muted">
                            No product image
                        </div>
                    @endif
                </div>

                <div class="row">
                    <div>
                        <h3>{{ $product->name }}</h3>

                        @if($product->name_zh)
                            <p class="muted">{{ $product->name_zh }}</p>
                        @endif

                        <p class="muted">{{ $product->category_name }}</p>
                    </div>

                    <span class="badge {{ $product->status === 'published' ? 'published' : '' }}">
                        {{ ucfirst($product->status) }}
                    </span>
                </div>

                @if($product->description || $product->description_zh)
                    <details class="section">
                        <summary>Description</summary>
                        <p class="muted" style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $product->description }}</p>
                        <p class="muted" style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $product->description_zh }}</p>
                    </details>
                @endif

                @if($product->status !== 'archived')
                    <details class="section">
                        <summary>
                            {{ $product->has_image ? 'Change photo' : 'Upload photo' }}
                        </summary>

                        <form method="POST"
                              enctype="multipart/form-data"
                              action="{{ route('academy.equipment.upload',$product->id) }}">

                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $catalogOrg }}">

                            <label>
                                JPG, PNG or WebP · Maximum 3 MB
                                <input type="file"
                                       name="image"
                                       accept="image/jpeg,image/png,image/webp"
                                       required>
                            </label>

                            <button type="submit" style="margin-top:12px">
                                Save photo
                            </button>
                        </form>
                    </details>
                @endif

                <div class="section">
                    <div class="row">
                        <strong>Sizes and prices</strong>
                        <span class="muted">{{ $options->count() }} options</span>
                    </div>

                    @forelse($options as $option)
                        <div class="option">

                            <div class="row">
                                <strong>{{ $option->name }}</strong>

                                <strong>
                                    RM {{ number_format($option->price_minor / 100,2) }}
                                </strong>
                            </div>

                            <div class="muted">
                                {{ $option->sku }}

                                @if($option->size)
                                    · {{ $option->size }}
                                @endif

                                @if($option->color)
                                    · {{ $option->color }}
                                @endif
                            </div>

                            @if($product->status !== 'archived')
                                <details>
                                    <summary>Change selling price</summary>

                                    <form method="POST"
                                          class="price"
                                          action="{{ route('academy.equipment.pricing',$option->id) }}">

                                        @csrf

                                        <input type="hidden"
                                               name="organization_id"
                                               value="{{ $catalogOrg }}">

                                        <input name="price"
                                               aria-label="Selling price in RM"
                                               inputmode="decimal"
                                               value="{{ number_format($option->price_minor / 100,2,'.','') }}"
                                               required>

                                        <button type="submit">Update price</button>
                                    </form>

                                    <p class="muted">
                                        Existing orders retain their original prices.
                                    </p>
                                </details>
                            @endif

                        </div>
                    @empty
                        <p class="muted" style="margin-top:12px">
                            Add a size or option before publishing.
                        </p>
                    @endforelse
                </div>

                @if($product->status !== 'archived')

                    <details class="section">
                        <summary>+ Add size or option</summary>

                        <form method="POST"
                              class="fields"
                              action="{{ route('academy.equipment.variant',$product->id) }}">

                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $catalogOrg }}">

                            <label>
                                Option name
                                <input name="name"
                                       placeholder="Size 140"
                                       maxlength="150"
                                       required>
                            </label>

                            <label>
                                SKU
                                <input name="sku"
                                       placeholder="DOBOK-140-W"
                                       maxlength="100"
                                       required>
                            </label>

                            <label>
                                Size
                                <input name="size"
                                       maxlength="80"
                                       placeholder="140">
                            </label>

                            <label>
                                Color
                                <input name="color"
                                       maxlength="80"
                                       placeholder="White">
                            </label>

                            <label class="wide">
                                Selling price (RM)
                                <input name="price"
                                       inputmode="decimal"
                                       placeholder="120.00"
                                       required>
                            </label>

                            <button type="submit" class="wide">
                                Add option
                            </button>

                        </form>
                    </details>

                    <div class="section row">

                        @if($product->status === 'draft' && $options->isNotEmpty())

                            <form method="POST"
                                  action="{{ route('academy.equipment.publish',$product->id) }}">

                                @csrf

                                <input type="hidden"
                                       name="organization_id"
                                       value="{{ $catalogOrg }}">

                                <button type="submit">
                                    Publish product
                                </button>
                            </form>

                        @endif

                        <details>
                            <summary>Archive product</summary>

                            <form method="POST"
                                  action="{{ route('academy.equipment.archive',$product->id) }}">

                                @csrf

                                <input type="hidden"
                                       name="organization_id"
                                       value="{{ $catalogOrg }}">

                                <label class="check">
                                    <input type="checkbox"
                                           name="confirmation"
                                           value="1"
                                           required>

                                    <span>
                                        Remove from sale. Archived products cannot
                                        be republished through this page.
                                    </span>
                                </label>

                                <button type="submit"
                                        class="danger"
                                        style="margin-top:12px">
                                    Confirm archive
                                </button>
                            </form>
                        </details>

                    </div>

                @endif

            </article>

        @empty

            <div class="panel empty" style="grid-column:1/-1">
                No products found.
            </div>

        @endforelse

    </section>

    @if($catalogProducts->hasPages())
        <div>{{ $catalogProducts->links() }}</div>
    @endif

</div>

@endsection
