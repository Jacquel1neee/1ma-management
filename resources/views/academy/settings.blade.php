@extends('layouts.management')

@section('title', 'Academy Settings | 1MA Digital')

@section('content')
<div class="academy-workspace">
@if(\Illuminate\Support\Facades\Schema::hasColumn('receiving_bank_accounts', 'is_default'))
<div class="mx-auto max-w-4xl p-4"><a class="underline" href="{{ route('bank.accounts.show','academy') }}">Academy Bank Accounts / 道馆收款账户</a></div>
@endif

<div class="mx-auto max-w-5xl px-4 pt-4">
    <a href="{{ route('academy.ownership.show') }}"
       class="inline-block rounded-lg border px-4 py-2">
        Ownership &amp; Authorization / 所有权与授权
    </a>
</div>

<main class="mx-auto max-w-4xl space-y-6 p-4 sm:p-8">
    <header>
        <a href="{{ route('admin.dashboard') }}"
           class="text-sm underline">
            Back to dashboard / 返回后台
        </a>
        <h1 class="mt-4 text-2xl font-bold">
            Academy Settings / 道馆设置
        </h1>
        <p class="mt-1 muted">
            {{ $profile['name'] }}
        </p>
    </header>

    @if(session('status'))
        <div role="status"
             class="rounded-lg academy-success p-4">
            {{ session('status') }}
        </div>
    @endif

    @if($errors->any())
        <div role="alert"
             class="rounded-lg academy-error p-4">
            <ul class="list-disc pl-5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="dashboard-panel panel">
        <h2 class="mb-4 text-lg font-semibold">
            Academy Profile / 道馆资料
        </h2>

        <form method="POST"
              action="{{ route('academy.settings.profile') }}"
              class="space-y-4">
            @csrf

            <input type="hidden"
                   name="organization_id"
                   value="{{ $profile['id'] }}">

            <label class="block">
                <span>Academy Name / 道馆名称</span>
                <input name="name"
                       required maxlength="255"
                       value="{{ old('name', $profile['name']) }}"
                       class="mt-1 w-full rounded-lg border p-3">
            </label>

            <label class="block">
                <span>Default Language / 默认语言</span>
                <select name="locale"
                        class="mt-1 w-full rounded-lg border p-3">
                    <option value="en"
                        @selected(old('locale', $profile['locale']) === 'en')>
                        English
                    </option>
                    <option value="zh"
                        @selected(old('locale', $profile['locale']) === 'zh')>
                        简体中文
                    </option>
                </select>
            </label>

            <dl class="grid gap-3 rounded-lg academy-subtle p-4 sm:grid-cols-3">
                @foreach([
                    'student_code_prefix' => 'Student Prefix',
                    'currency' => 'Currency',
                    'timezone' => 'Timezone',
                ] as $key => $label)
                    <div>
                        <dt class="text-sm muted">
                            {{ $label }}
                        </dt>
                        <dd class="font-medium">
                            {{ $profile[$key] }}
                        </dd>
                    </div>
                @endforeach
            </dl>

            <button class="rounded-lg academy-primary px-5 py-3 text-white">
                Save Profile / 保存资料
            </button>
        </form>
    </section>

    <section class="dashboard-panel panel">
        <h2 class="mb-4 text-lg font-semibold">
            Branding & Contact / 品牌与联系方式
        </h2>

        <form method="POST"
              action="{{ route('academy.settings.branding') }}"
              class="space-y-4">
            @csrf

            <input type="hidden"
                   name="organization_id"
                   value="{{ $profile['id'] }}">

            @foreach([
                'tagline' => ['Tagline / 标语', 'text', 150],
                'contact_email' => ['Email / 电邮', 'email', 254],
                'contact_phone' => ['Phone / 电话', 'tel', 30],
                'whatsapp_number' => ['WhatsApp (+60...)', 'tel', 16],
                'address' => ['Address / 地址', 'text', 500],
            ] as $key => [$label, $type, $max])
                <label class="block">
                    <span>{{ $label }}</span>
                    <input name="{{ $key }}"
                           type="{{ $type }}"
                           maxlength="{{ $max }}"
                           value="{{ old($key, $settings[$key]) }}"
                           class="mt-1 w-full rounded-lg border p-3">
                </label>
            @endforeach

            <div class="grid gap-4 sm:grid-cols-2">
                @foreach([
                    'primary_color' => 'Primary Color / 主色',
                    'secondary_color' => 'Secondary Color / 辅色',
                ] as $key => $label)
                    <label class="block">
                        <span>{{ $label }}</span>
                        <input name="{{ $key }}"
                               type="color"
                               value="{{ old($key, $settings[$key]) }}"
                               class="mt-1 h-12 w-full rounded-lg border">
                    </label>
                @endforeach
            </div>

            <button class="rounded-lg academy-primary px-5 py-3 text-white">
                Save Settings / 保存设置
            </button>
        </form>
    </section>

    <section class="dashboard-panel panel">
        <h2 class="mb-4 text-lg font-semibold">
            Academy Logos / 道馆标志
        </h2>

        <p class="mb-4 text-sm muted">
            PNG only. Maximum 2 MB, 2048 × 2048 pixels.
        </p>

        <div class="grid gap-5 sm:grid-cols-2">
            @foreach(['light', 'dark'] as $variant)
                <form method="POST"
                      enctype="multipart/form-data"
                      action="{{ route('academy.settings.logo', $variant) }}"
                      class="space-y-3 rounded-lg border p-4">
                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $profile['id'] }}">

                    <h3 class="font-semibold">
                        {{ ucfirst($variant) }} Mode Logo
                    </h3>

                    @php
                        $previewUrl = app(
                            \App\Services\AcademyBrandingService::class
                        )->logoUrl(request(), $variant);
                    @endphp

                    @if($previewUrl)
                        <img
                            src="{{ $previewUrl }}"
                            alt="{{ $profile['name'] }}"
                            class="h-24 w-full object-contain">
                    @endif

                    <input type="file"
                           name="logo"
                           accept="image/png"
                           required
                           class="block w-full text-sm">

                    <button class="rounded-lg academy-primary px-4 py-2 text-white">
                        Upload / 上传
                    </button>
                </form>

                @if($profile['logo_'.$variant])
                    <form method="POST"
                          action="{{ route('academy.settings.logo.remove', $variant) }}"
                          class="rounded-lg border p-4">
                        @csrf
                        @method('DELETE')

                        <input type="hidden"
                               name="organization_id"
                               value="{{ $profile['id'] }}">

                        <label class="mb-3 flex items-center gap-2">
                            <input type="checkbox" required>
                            <span class="text-sm">
                                Confirm logo removal / 确认移除标志
                            </span>
                        </label>

                        <button type="submit"
                                class="rounded-lg border border-red-600 px-4 py-2 text-red-700">
                            Remove {{ ucfirst($variant) }} Logo
                        </button>
                    </form>
                @endif
            @endforeach
        </div>
    </section>
</main>
</div>
@endsection
