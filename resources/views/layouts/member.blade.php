<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title','Member Portal | 1MA Digital')</title>

    <script>
        try {
            const saved = localStorage.getItem('1ma-theme');
            document.documentElement.dataset.theme =
                saved === 'dark' || saved === 'light'
                    ? saved
                    : (matchMedia('(prefers-color-scheme: dark)').matches
                        ? 'dark' : 'light');
        } catch {
            document.documentElement.dataset.theme = 'light';
        }
    </script>

    @vite(['resources/css/app.css','resources/js/app.js'])

    <style>
        .mp-body {
            --mp-bg:#f5f6f8;
            --mp-surface:#fff;
            --mp-text:#17191f;
            --mp-muted:#697180;
            --mp-border:#e4e7ec;
            --mp-soft:#f0f2f5;
            min-height:100vh;
            margin:0;
            color:var(--mp-text);
            background:var(--mp-bg);
            font-family:system-ui,-apple-system,BlinkMacSystemFont,sans-serif;
        }

        html[data-theme="dark"] .mp-body {
            --mp-bg:#101012;
            --mp-surface:#19191d;
            --mp-text:#f5f5f7;
            --mp-muted:#a8a8b2;
            --mp-border:#303038;
            --mp-soft:#24242b;
        }

        .mp-body * {box-sizing:border-box}

        .mp-shell {
            max-width:1160px;
            margin:0 auto;
            padding:0 34px;
        }

        .mp-top {
            background:var(--mp-surface);
            border-bottom:1px solid var(--mp-border);
        }

        .mp-header {
            min-height:80px;
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:16px;
        }

        .mp-brand {
            display:flex;
            align-items:center;
            gap:13px;
            color:inherit;
            text-decoration:none;
            min-width:0;
        }

        .mp-brand img {
            width:68px;
            height:49px;
            object-fit:contain;
        }

        .mp-brand strong {
            display:block;
            font-size:16px;
            font-weight:750;
            overflow-wrap:anywhere;
        }

        .mp-brand small {
            display:block;
            font-size:12px;
            margin-top:4px;
            color:var(--mp-muted);
        }

        .mp-tools {
            display:flex;
            gap:10px;
            align-items:center;
            flex-shrink:0;
        }

        .mp-tool {
            min-height:40px;
            padding:9px 13px;
            border:1px solid var(--mp-border);
            border-radius:11px;
            background:var(--mp-surface);
            color:inherit;
            text-decoration:none;
            font-size:13px;
            cursor:pointer;
        }

        .mp-main {padding-top:34px;padding-bottom:45px}

        .mp-hero {
            position:relative;
            overflow:hidden;
            border-radius:23px;
            background:linear-gradient(115deg,#17171b 20%,#30151c 100%);
            color:white;
            padding:35px 38px;
            margin-bottom:30px;
        }

        .mp-hero:after {
            content:"";
            position:absolute;
            right:-50px;
            top:-90px;
            width:280px;
            height:280px;
            border:42px solid #ffffff08;
            border-radius:50%;
            pointer-events:none;
        }

        .mp-hero h1 {
            font-size:clamp(25px,3.4vw,38px);
            line-height:1.2;
            letter-spacing:-1px;
            margin:10px 0;
            font-weight:750;
            overflow-wrap:anywhere;
        }

        .mp-hero p {
            font-size:14px;
            margin:0;
            line-height:1.6;
            color:#c4c4ce;
        }

        .mp-hero .mp-kicker {
            font-size:11px;
            color:#ff8490;
            font-weight:700;
            letter-spacing:2.3px;
        }

        .mp-heading {
            font-weight:700;
            font-size:20px;
            margin:0 0 16px;
        }

        .mp-grid {
            display:grid;
            grid-template-columns:repeat(3,minmax(0,1fr));
            gap:17px;
        }

        .mp-card {
            display:flex;
            flex-direction:column;
            justify-content:space-between;
            min-height:188px;
            background:var(--mp-surface);
            color:inherit;
            border:1px solid var(--mp-border);
            padding:22px;
            border-radius:19px;
            text-decoration:none;
            transition:transform .18s,border-color .18s;
            gap:18px;
            min-width:0;
        }

        .mp-card:hover {
            border-color:var(--brand,#d7192c);
            transform:translateY(-3px);
        }

        .mp-card-top {
            display:flex;
            justify-content:space-between;
            align-items:center;
        }

        .mp-icon {
            width:48px;
            height:48px;
            border-radius:15px;
            display:grid;
            place-items:center;
            background:#e11d3210;
            color:var(--brand,#d7192c);
        }

        .mp-icon svg {
            width:24px;
            height:24px;
        }

        .mp-arrow {
            font-size:23px;
            color:var(--mp-muted);
        }

        .mp-card strong {
            display:block;
            font-size:17px;
            font-weight:700;
            overflow-wrap:anywhere;
        }

        .mp-card p {
            margin:7px 0 0;
            font-size:13px;
            line-height:1.55;
            color:var(--mp-muted);
        }

        .mp-account {
            display:flex;
            justify-content:space-between;
            align-items:center;
            gap:12px;
            flex-wrap:wrap;
            margin-top:28px;
            padding:18px 22px;
            border:1px solid var(--mp-border);
            border-radius:16px;
            background:var(--mp-surface);
        }

        .mp-account form {margin:0}

        .mp-account a,.mp-account button {
            padding:0;
            border:0;
            color:inherit;
            background:none;
            cursor:pointer;
            text-decoration:none;
            font-size:14px;
            font-weight:600;
        }

        .mp-account button {color:#e11d32}

        .mp-footer {
            display:flex;
            justify-content:space-between;
            flex-wrap:wrap;
            gap:10px;
            color:var(--mp-muted);
            padding:24px 0;
            font-size:12px;
        }

        .mp-body a:focus-visible,
        .mp-body button:focus-visible {
            outline:3px solid var(--brand,#d7192c);
            outline-offset:4px;
        }

        @media(max-width:850px) {
            .mp-grid {grid-template-columns:repeat(2,minmax(0,1fr))}
            .mp-shell {padding-left:22px;padding-right:22px}
        }

        @media(max-width:600px) {
            .mp-shell {padding-left:16px;padding-right:16px}
            .mp-header {min-height:70px;gap:8px;flex-wrap:wrap;padding:10px 0}
            .mp-brand {gap:8px}
            .mp-brand img {width:48px;height:38px}
            .mp-brand strong {font-size:13px}
            .mp-brand small {font-size:11px}
            .mp-tools {gap:6px}
            .mp-tool {padding:8px 10px}
            .mp-main {padding-top:20px}
            .mp-hero {padding:25px 21px;margin-bottom:24px}
            .mp-grid {gap:12px}
            .mp-card {padding:15px;min-height:165px;gap:15px}
            .mp-card strong {font-size:15px}
            .mp-card p {font-size:12px}
            .mp-icon {width:40px;height:40px}
            .mp-icon svg {width:21px;height:21px}
            .mp-site-label {display:none}
            .mp-account {padding:16px}
        }

        @media(max-width:340px) {
            .mp-grid {grid-template-columns:1fr}
        }

        @media(prefers-reduced-motion:reduce) {
            .mp-card {transition:none}
        }
    </style>
</head>

@php
    $memberBranding = app(\App\Services\AcademyBrandingService::class);
    $memberOrganization = $memberBranding->organization(request());

    $memberLightLogo = $memberOrganization
        ? $memberBranding->logoUrl(request(),'light')
        : null;

    $memberDarkLogo = $memberOrganization
        ? $memberBranding->logoUrl(request(),'dark')
        : null;

    $memberAppearance = app(
        \App\Services\AcademyAppearanceService::class
    )->resolve(request());
@endphp

<body class="mp-body"
      style="--brand:{{ $memberAppearance['primary_color'] }}">

<header class="mp-top">

    <div class="mp-shell mp-header">

        <a class="mp-brand" href="{{ route('member.dashboard') }}">

            <img class="logo-light"
                 src="{{ $memberLightLogo ?: asset('images/branding/logo-light-normalized.png') }}"
                 alt="{{ $memberOrganization?->name ?? 'One Martial Art' }}">

            <img class="logo-dark"
                 src="{{ $memberDarkLogo ?: asset('images/branding/logo-dark-normalized.png') }}"
                 alt="{{ $memberOrganization?->name ?? 'One Martial Art' }}">

            <div>
                <strong>{{ $memberOrganization?->name ?? '1MA Digital' }}</strong>

                <small data-en="Parent &amp; Student Portal"
                       data-zh="家长与学生中心">
                    Parent &amp; Student Portal
                </small>
            </div>

        </a>

        <div class="mp-tools">

            <a class="mp-tool"
               href="{{ url('/') }}"
               target="_blank"
               rel="noopener noreferrer"
               aria-label="View Site">
                ↗ <span class="mp-site-label"
                        data-en="View Site"
                        data-zh="查看官网">View Site</span>
            </a>

            <x-shared.language-selector variant="toolbar-button" />

            <button type="button"
                    class="mp-tool"
                    id="theme-toggle"
                    aria-label="Change theme">
                ☾
            </button>

        </div>

    </div>

</header>

<main class="mp-shell mp-main">
    @yield('content')
</main>

<footer class="mp-shell mp-footer">
    <span>© {{ date('Y') }} {{ $memberOrganization?->name ?? 'One Martial Art' }}</span>
    <span>Powered by 1MA Digital</span>
</footer>

</body>
</html>
