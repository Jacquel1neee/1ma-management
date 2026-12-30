@extends('layouts.management')

@section('title', 'Academy Settings | 1MA Digital')

@section('content')

<style>
.ui-settings {
    max-width: 1180px;
    margin: 0 auto;
    color: var(--text);
}
.ui-settings .settings-heading {
    margin-bottom: 28px;
}
.ui-settings .settings-heading h1 {
    margin: 8px 0;
    font-size: clamp(26px, 3vw, 36px);
    line-height: 1.2;
    font-weight: 750;
    letter-spacing: -.7px;
}
.ui-settings .settings-heading p {
    color: var(--muted, #888);
    font-size: 14px;
}
.ui-settings .settings-back {
    font-size: 13px;
    color: var(--brand);
    font-weight: 600;
}
.ui-settings .settings-layout {
    display: grid;
    grid-template-columns: 230px minmax(0, 1fr);
    align-items: start;
    gap: 24px;
}
.ui-settings .settings-menu {
    position: sticky;
    top: 104px;
    border: 1px solid var(--border);
    background: var(--surface);
    border-radius: 18px;
    padding: 12px;
    display: grid;
    gap: 5px;
}
.ui-settings .settings-menu-title {
    margin: 12px 12px 5px;
    color: var(--muted, #888);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.2px;
    text-transform: uppercase;
}
.ui-settings .settings-menu a {
    display: flex;
    align-items: center;
    gap: 11px;
    border-radius: 11px;
    padding: 13px 12px;
    font-size: 14px;
    font-weight: 550;
    transition: background .16s ease;
}
.ui-settings .settings-menu a:hover,
.ui-settings .settings-menu a:focus-visible {
    background: color-mix(in srgb, var(--brand) 10%, transparent);
    color: var(--brand);
}
.ui-settings .settings-menu svg {
    width: 18px;
    height: 18px;
    flex-shrink: 0;
}
.ui-settings .settings-main {
    display: grid;
    gap: 22px;
    min-width: 0;
}
.ui-settings .settings-card {
    padding: clamp(18px, 3vw, 30px);
    border-radius: 20px;
    border: 1px solid var(--border);
    background: var(--surface);
    min-width: 0;
    scroll-margin-top: 110px;
}
.ui-settings .settings-card:target {
    border-color: var(--brand);
}
.ui-settings .settings-card h2 {
    font-weight: 700;
    font-size: 19px;
    margin: 0 0 22px;
    padding-bottom: 16px;
    border-bottom: 1px solid var(--border);
}
.ui-settings .settings-card label.block {
    display: grid;
    gap: 7px;
    min-width: 0;
    font-size: 14px;
    font-weight: 500;
}
.ui-settings .settings-card input:not([type=checkbox]):not([type=hidden]),
.ui-settings .settings-card select {
    width: 100%;
    max-width: 100%;
    min-width: 0;
    min-height: 46px;
    border: 1px solid var(--border);
    border-radius: 11px;
    background: var(--bg);
    color: var(--text);
    padding: 11px 13px;
    font-size: 14px;
}
.ui-settings .settings-card input[type=color] {
    min-height: 52px;
    padding: 5px !important;
    cursor: pointer;
}
.ui-settings .settings-card input:focus,
.ui-settings .settings-card select:focus {
    outline: 2px solid var(--brand);
    outline-offset: 2px;
}
.ui-settings .settings-card button {
    border-radius: 11px;
    min-height: 44px;
    font-size: 14px;
    font-weight: 600;
}
.ui-settings .settings-card .academy-primary {
    background: var(--brand);
    color: white;
}
.ui-settings .settings-card .academy-primary:hover {
    background: var(--brand-hover, var(--brand));
}
.ui-settings .settings-card dl {
    border-radius: 12px;
    overflow-wrap: anywhere;
}
.ui-settings .settings-card img {
    max-width: 100%;
    object-fit: contain;
}
.ui-settings .settings-card form {
    min-width: 0;
}
@media (max-width: 900px) {
    .ui-settings .settings-layout {
        grid-template-columns: minmax(0, 1fr);
        gap: 16px;
    }
    .ui-settings .settings-menu {
        position: static;
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        padding: 10px;
    }
    .ui-settings .settings-menu-title {
        grid-column: 1 / -1;
    }
    .ui-settings .settings-menu a {
        padding: 12px 9px;
        font-size: 13px;
        overflow-wrap: anywhere;
    }
    .ui-settings .settings-card button {
        width: 100%;
    }
}
@media (max-width: 420px) {
    .ui-settings .settings-menu {
        grid-template-columns: 1fr;
    }
}
</style>

<div class="academy-workspace ui-settings"
     data-ui="academy-settings">

    <header class="settings-heading">
        <a class="settings-back"
           href="{{ route('admin.dashboard') }}">
            <span data-en="← Back to dashboard"
                  data-zh="← 返回工作台">← Back to dashboard</span>
        </a>

        <h1 data-en="Academy Settings"
            data-zh="道馆设置">Academy Settings</h1>

        <p>{{ $profile['name'] }}</p>
    </header>

    <div class="settings-layout">

        <nav class="settings-menu"
             aria-label="Academy settings navigation">

            <div class="settings-menu-title"
                 data-en="Academy"
                 data-zh="道馆管理">Academy</div>

            <a href="#academy-profile">
                <x-management.icon name="users" />
                <span data-en="Academy Profile"
                      data-zh="道馆资料">Academy Profile</span>
            </a>


            @php
                $studentPrefixService = app(
                    \App\Services\AcademyStudentPrefixService::class
                );

                $studentPrefixReady = $studentPrefixService->ready();
            @endphp

            @if($studentPrefixReady)
                <a href="#student-id">
                    <x-management.icon name="users" />
                    <span data-en="Student ID"
                          data-zh="学生编号">Student ID</span>
                </a>
            @endif

            <a href="#academy-branding">
                <x-management.icon name="settings" />
                <span data-en="Branding & Contact"
                      data-zh="品牌与联系方式">Branding & Contact</span>
            </a>

            <a href="#academy-logos">
                <x-management.icon name="globe" />
                <span data-en="Logo & Appearance"
                      data-zh="标志与外观">Logo & Appearance</span>
            </a>

            @if(
                \Illuminate\Support\Facades\Route::has('bank.accounts.show')
                && \Illuminate\Support\Facades\Schema::hasColumn(
                    'receiving_bank_accounts', 'is_default'
                )
            )
                <div class="settings-menu-title"
                     data-en="Finance"
                     data-zh="财务设置">Finance</div>

                <a href="{{ route('bank.accounts.show','academy') }}">
                    <x-management.icon name="wallet" />
                    <span data-en="Academy Bank Accounts"
                          data-zh="道馆收款账户">Academy Bank Accounts</span>
                </a>

                <a href="{{ route('bank.accounts.show','personal') }}">
                    <x-management.icon name="wallet" />
                    <span data-en="My Bank Account Settings"
                          data-zh="我的收款账户">My Bank Account Settings</span>
                </a>
            @endif

            <div class="settings-menu-title"
                 data-en="Access"
                 data-zh="权限管理">Access</div>

            @if(\Illuminate\Support\Facades\Route::has('academy.ownership.show'))
                <a href="{{ route('academy.ownership.show') }}">
                    <x-management.icon name="shield" />
                    <span data-en="Ownership & Authorization"
                          data-zh="所有权与授权">Ownership &amp; Authorization</span>
                </a>
            @endif

        </nav>

        <div class="settings-main">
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

    <section id="academy-profile" class="dashboard-panel panel settings-card">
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


    @if($studentPrefixReady)
        @include('academy.student-prefix', [
            'prefixHistory' => $studentPrefixService->history(request()),
        ])
    @endif

    <section id="academy-branding" class="dashboard-panel panel settings-card">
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

    <section id="academy-logos" class="dashboard-panel panel settings-card">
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

        </div>
    </div>
</div>

<style id="ui-settings-switcher">

.ui-settings .settings-menu {
    padding: 12px;
    border-radius: 18px;
}

.ui-settings .settings-menu a {
    position: relative;
    min-height: 46px;
    line-height: 1.4;
    border: 1px solid transparent;
}

.ui-settings .settings-menu a[aria-current="location"] {
    color: var(--brand);
    font-weight: 650;
    background: color-mix(
        in srgb, var(--brand) 10%, transparent
    );
    border-color: color-mix(
        in srgb, var(--brand) 20%, transparent
    );
}

.ui-settings .settings-card[hidden] {
    display: none !important;
}

.ui-settings .settings-card {
    box-shadow: none;
    border-color: var(--border);
    min-width: 0;
}

.ui-settings .settings-card:target {
    border-color: var(--border);
}

.ui-settings .settings-heading {
    margin-bottom: 24px;
}

.ui-settings .settings-heading h1 {
    letter-spacing: -.8px;
}

.ui-settings .settings-main {
    align-content: start;
}

.ui-settings .settings-card input,
.ui-settings .settings-card select {
    max-width: 100%;
    min-width: 0;
}

.ui-settings .settings-card label.block {
    font-weight: 500;
}

.ui-settings .settings-card button {
    transition: opacity .15s ease;
}

.ui-settings .settings-card button:hover {
    opacity: .91;
}

.ui-settings .settings-menu-title {
    letter-spacing: 1.1px;
    font-size: 10px;
}

.ui-settings .settings-card h2 {
    font-size: 21px;
    letter-spacing: -.35px;
}

.ui-settings .settings-card h2:focus {
    outline: none;
}

@media(min-width: 901px) {

    .ui-settings .settings-layout {
        grid-template-columns: 245px minmax(0, 1fr);
        gap: 26px;
    }

    .ui-settings .settings-card {
        padding: 30px;
    }

    .ui-settings .settings-card form {
        max-width: 760px;
    }
}

@media(max-width: 900px) {

    .ui-settings .settings-menu {
        grid-template-columns: repeat(
            2, minmax(0, 1fr)
        );
        gap: 6px;
    }

    .ui-settings .settings-menu-title {
        margin-top: 9px;
        margin-bottom: 1px;
    }

    .ui-settings .settings-menu a {
        padding: 11px 9px;
        font-size: 13px;
    }

    .ui-settings .settings-card {
        padding: 19px;
    }

    .ui-settings .settings-card h2 {
        font-size: 18px;
    }

    .ui-settings .settings-layout {
        gap: 16px;
    }
}

@media(max-width: 360px) {
    .ui-settings .settings-menu {
        grid-template-columns: 1fr;
    }
}
</style>

<script>
(() => {

    const root = document.querySelector(
        '[data-ui="academy-settings"]'
    );

    if (!root) {
        return;
    }

    const sections = Array.from(
        root.querySelectorAll(
            '.settings-main > .settings-card[id]'
        )
    );

    const links = Array.from(
        root.querySelectorAll(
            '.settings-menu a[href^="#"]'
        )
    );

    if (sections.length < 3 || sections.length !== links.length) {
        return;
    }

    const allowed = new Set(
        sections.map(section => section.id)
    );

    const showAllForErrors = Boolean(
        root.querySelector('[role="alert"]')
    );

    function activate(id, focus = false) {

        if (!allowed.has(id)) {
            id = sections[0].id;
        }

        sections.forEach(section => {
            section.hidden = section.id !== id;
        });

        links.forEach(link => {

            if (link.getAttribute('href') === '#' + id) {
                link.setAttribute(
                    'aria-current',
                    'location'
                );
            } else {
                link.removeAttribute('aria-current');
            }
        });

        if (focus) {
            const section = document.getElementById(id);

            const heading = section.querySelector('h2');

            if (heading) {
                heading.setAttribute('tabindex', '-1');
                heading.focus({preventScroll: true});
            }

            if (window.innerWidth <= 900) {
                section.scrollIntoView({
                    block: 'start',
                    behavior: 'auto'
                });
            }
        }
    }

    links.forEach(link => {

        link.addEventListener('click', event => {

            if (
                event.ctrlKey ||
                event.metaKey ||
                event.shiftKey ||
                event.altKey
            ) {
                return;
            }

            const id = link.getAttribute('href').slice(1);

            if (!allowed.has(id)) {
                return;
            }

            event.preventDefault();

            if (location.hash !== '#' + id) {
                history.pushState(null, '', '#' + id);
            }

            activate(id, true);
        });
    });

    window.addEventListener('popstate', () => {
        activate(location.hash.slice(1));
    });

    window.addEventListener('hashchange', () => {
        activate(location.hash.slice(1));
    });

    if (!showAllForErrors) {
        activate(location.hash.slice(1));
    }

})();
</script>


@endsection
