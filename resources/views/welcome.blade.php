<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport"
          content="width=device-width,initial-scale=1,viewport-fit=cover">

    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#101012">

    <title>One Martial Art | 1MA Digital</title>

    @vite(['resources/css/app.css','resources/js/app.js'])

    <style>
        .one-site {
            --red:#e11d32;
            margin:0;
            min-height:100vh;
            color:#f7f7f8;
            background:#101012;
            font-family:system-ui,-apple-system,BlinkMacSystemFont,sans-serif;
        }

        .one-site * {box-sizing:border-box}

        .one-site a {text-decoration:none;color:inherit}

        .one-site .wrap {
            max-width:1250px;
            margin:0 auto;
            padding:0 44px;
        }

        .one-site .top {
            display:flex;
            justify-content:space-between;
            align-items:center;
            min-height:90px;
            gap:24px;
            border-bottom:1px solid #ffffff1c;
        }

        .one-site .identity {
            display:flex;
            align-items:center;
            gap:12px;
        }

        .one-site .identity img {
            width:76px;
            height:58px;
            object-fit:contain;
        }

        .one-site .identity strong {
            font-size:15px;
            letter-spacing:1.8px;
            line-height:1.2;
        }

        .one-site .identity small {
            display:block;
            color:#a7a7b0;
            font-size:10px;
            letter-spacing:2.3px;
            margin-top:6px;
        }

        .one-site .nav {
            display:flex;
            align-items:center;
            gap:20px;
            flex-wrap:wrap;
            font-size:14px;
            font-weight:600;
        }

        .one-site .red-button {
            display:inline-flex;
            justify-content:center;
            align-items:center;
            background:var(--red);
            padding:13px 24px;
            color:white;
            border-radius:10px;
            font-weight:650;
            border:0;
            cursor:pointer;
        }

        .one-site .login-menu {
            position:relative;
        }

        .one-site .login-menu summary {
            list-style:none;
        }

        .one-site .login-menu summary::-webkit-details-marker {
            display:none;
        }

        .one-site .dropdown {
            position:absolute;
            right:0;
            top:calc(100% + 12px);
            width:min(300px,85vw);
            padding:8px;
            background:#202024;
            border:1px solid #39393f;
            border-radius:16px;
            box-shadow:0 20px 60px #0006;
            z-index:30;
        }

        .one-site .dropdown a {
            display:block;
            padding:15px;
            border-radius:10px;
        }

        .one-site .dropdown a:hover {background:#ffffff0d}

        .one-site .dropdown small {
            display:block;
            color:#b1b1ba;
            font-weight:400;
            margin-top:5px;
        }

        .one-site .hero {
            display:grid;
            grid-template-columns:1.3fr 1fr;
            gap:64px;
            align-items:center;
            min-height:510px;
            padding:72px 0;
        }

        .one-site .eyebrow {
            color:#ff6675;
            font-size:12px;
            font-weight:700;
            letter-spacing:3px;
            text-transform:uppercase;
        }

        .one-site h1 {
            font-size:clamp(50px,6.3vw,96px);
            font-weight:850;
            line-height:1.02;
            letter-spacing:-3px;
            margin:22px 0;
        }

        .one-site h1 span {color:var(--red)}

        .one-site .intro {
            max-width:510px;
            color:#b6b6bf;
            font-size:17px;
            line-height:1.75;
            margin:0 0 28px;
        }

        .one-site .hero-mark {
            display:grid;
            place-items:center;
            position:relative;
            aspect-ratio:1.15;
            border-radius:30px;
            overflow:hidden;
            background:
                radial-gradient(ellipse at center,#44101b 0%,#1c1216 45%,#151518 80%);
            border:1px solid #ffffff12;
        }

        .one-site .hero-mark img {
            width:84%;
            max-height:320px;
            object-fit:contain;
            position:relative;
        }

        .one-site .entry-grid {
            display:grid;
            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:18px;
            padding-bottom:54px;
        }

        .one-site .entry {
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:20px;
            padding:28px;
            border:1px solid #303034;
            border-radius:20px;
            background:#19191d;
            transition:border-color .2s,transform .2s;
        }

        .one-site .entry:hover {
            border-color:var(--red);
            transform:translateY(-3px);
        }

        .one-site .entry strong {
            font-size:21px;
            font-weight:700;
        }

        .one-site .entry p {
            color:#b0b0b9;
            font-size:14px;
            line-height:1.6;
            margin:8px 0 0;
        }

        .one-site .entry .arrow {
            flex-shrink:0;
            display:grid;
            place-items:center;
            width:44px;
            height:44px;
            border-radius:50%;
            color:#ff6474;
            background:#e11d3217;
            font-size:23px;
        }

        .one-site footer {
            display:flex;
            gap:12px;
            flex-wrap:wrap;
            justify-content:space-between;
            border-top:1px solid #ffffff17;
            padding:24px 0;
            font-size:12px;
            color:#8e8e99;
        }

        .one-site a:focus-visible,
        .one-site summary:focus-visible {
            outline:3px solid #ff6474;
            outline-offset:5px;
        }

        @media(max-width:800px) {
            .one-site .wrap {padding:0 22px}
            .one-site .hero {
                grid-template-columns:1fr;
                gap:32px;
                padding:52px 0 32px;
            }
            .one-site .hero-mark {
                aspect-ratio:2;
            }
            .one-site .hero-mark img {
                width:65%;
                max-height:185px;
            }
            .one-site .entry-grid {
                grid-template-columns:1fr;
                padding-bottom:35px;
            }
            .one-site .top {
                min-height:76px;
                gap:12px;
                flex-wrap:wrap;
                padding:12px 0;
            }
            .one-site .identity strong {font-size:12px}
            .one-site .identity img {width:55px;height:44px}
            .one-site .identity small {font-size:9px}
            .one-site .nav {gap:12px;font-size:13px}
            .one-site .entry {padding:20px}
            .one-site .entry strong {font-size:18px}
            .one-site .red-button {padding:11px 17px}
            .one-site h1 {letter-spacing:-2px}
        }

        @media(max-width:550px) {
            .one-site .nav {
                width:100%;
                justify-content:space-between;
            }
            .one-site .hero {padding-top:38px}
            .one-site .intro {font-size:15px}
        }

        @media(prefers-reduced-motion:reduce) {
            .one-site .entry {transition:none}
        }
    </style>
</head>

<body class="one-site">

@php
    $memberEntry = auth()->check()
        ? route('member.dashboard')
        : route('login',['portal'=>'member']);

    $adminEntry = auth()->check()
        ? route('admin.dashboard')
        : route('login',['portal'=>'admin']);

    $activeSiteRole = request()->attributes->get('active_role');

    $sitePortal = auth()->check()
        ? app(\App\Services\ActiveRoleAuthorization::class)->portal(auth()->user())
        : null;

    if (auth()->check() && $sitePortal !== 'member') {
        $memberEntry = route('account.role.select');
    }

    if (auth()->check() && $sitePortal !== 'admin') {
        $adminEntry = route('account.role.select');
    }

    $siteStoreEnabled =
        config('organization.authorization_enabled',false)
        && config('equipment.store_enabled',false)
        && config('equipment.preorders_enabled',false)
        && \Illuminate\Support\Facades\Route::has('academy.equipment.store')
        && \Illuminate\Support\Facades\Schema::hasTable('academy_equipment_preorders');
@endphp

<div class="wrap">

    <header class="top">

        <a class="identity" href="{{ url('/') }}">
            <img src="{{ asset('images/branding/logo-dark-normalized.png') }}"
                 alt="One Martial Art">

            <div>
                <strong>ONE MARTIAL ART</strong>
                <small>GTF TAEKWONDO</small>
            </div>
        </a>

        <nav class="nav" aria-label="Website navigation">

            @if($siteStoreEnabled && (!auth()->check() || $activeSiteRole === 'parent'))
                <a href="{{ route('academy.equipment.store') }}"
                   data-ui="equipment-public-entry">
                    Equipment Store
                </a>
            @elseif($siteStoreEnabled && $activeSiteRole === 'owner')
                <a href="{{ route('academy.equipment.index') }}"
                   data-ui="equipment-public-entry">
                    Equipment
                </a>
            @endif

            @auth
                <a href="{{ route('dashboard') }}" class="red-button">
                    My portal →
                </a>
            @else
                <details class="login-menu">
                    <summary class="red-button">
                        Login ▾
                    </summary>

                    <div class="dropdown">
                        <a href="{{ $memberEntry }}">
                            Parent &amp; Student Portal
                            <small>家长与学生中心</small>
                        </a>

                        <a href="{{ $adminEntry }}">
                            Admin Portal
                            <small>道馆管理后台</small>
                        </a>
                    </div>
                </details>
            @endauth

        </nav>

    </header>

    <main>

        <section class="hero">

            <div>
                <div class="eyebrow">GTF Taekwondo</div>

                <h1>
                    ONE TEAM.<br>
                    <span>ONE DREAM.</span>
                </h1>

                <p class="intro">
                    Welcome to One Martial Art.
                    Access your academy, manage your activities
                    and stay connected with your training community.
                </p>

                <a class="red-button" href="#portals">
                    Access your portal ↓
                </a>
            </div>

            <div class="hero-mark">
                <img src="{{ asset('images/branding/logo-dark-normalized.png') }}"
                     alt="One Martial Art 一武館">
            </div>

        </section>

        <section id="portals"
                 class="entry-grid"
                 aria-label="Portal selection">

            <a href="{{ $memberEntry }}"
               class="entry"
               data-ui="member-portal-entry">

                <div>
                    <strong>Parent &amp; Student Portal</strong>

                    <p>
                        家长与学生中心<br>
                        Grading, competitions, equipment and payments.
                    </p>
                </div>

                <span class="arrow" aria-hidden="true">→</span>
            </a>

            <a href="{{ $adminEntry }}"
               class="entry"
               data-ui="admin-portal-entry">

                <div>
                    <strong>Admin Portal</strong>

                    <p>
                        道馆管理后台<br>
                        Manage your academy and daily operations.
                    </p>
                </div>

                <span class="arrow" aria-hidden="true">→</span>
            </a>

        </section>

    </main>

    <footer>
        <span>© {{ date('Y') }} One Martial Art</span>
        <span>Powered by 1MA Digital</span>
    </footer>

</div>

</body>
</html>
