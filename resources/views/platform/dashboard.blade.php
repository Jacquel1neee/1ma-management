<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Platform Console | 1MA Digital</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        :root {
            color-scheme: light dark;
        }

        body {
            margin: 0;
            font-family: system-ui, sans-serif;
            background: #f5f5f5;
            color: #18181b;
        }

        .platform-header {
            background: #151515;
            color: #fff;
            padding: 18px 24px;
            border-bottom: 3px solid #df2029;
        }

        .platform-container {
            max-width: 1100px;
            margin: auto;
            padding: 24px 18px;
        }

        .platform-grid {
            display: grid;
            grid-template-columns:
                repeat(auto-fit, minmax(220px, 1fr));
            gap: 14px;
            margin: 24px 0;
        }

        .platform-card {
            border: 1px solid #ddd;
            border-radius: 14px;
            background: #fff;
            padding: 20px;
        }

        .platform-muted {
            color: #71717a;
            font-size: 14px;
        }

        .platform-status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 6px;
            background: #e4e4e7;
            color: #52525b;
            font-size: 12px;
        }

        .platform-input {
            width: 100%;
            max-width: 320px;
            padding: 12px;
            border: 1px solid #a1a1aa;
            border-radius: 8px;
            background: transparent;
            margin: 10px 0;
            box-sizing: border-box;
        }

        .platform-button {
            background: #df2029;
            color: #fff;
            border: 0;
            padding: 12px 18px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
        }

        .platform-logout {
            margin-top: 16px;
            background: transparent;
            border: 1px solid #a1a1aa;
            padding: 10px 18px;
            border-radius: 8px;
            cursor: pointer;
        }

        @media (prefers-color-scheme: dark) {
            body {
                background: #101010;
                color: #fafafa;
            }

            .platform-card {
                background: #191919;
                border-color: #333;
            }

            .platform-muted {
                color: #a1a1aa;
            }
        }

        @media (max-width: 480px) {
            .platform-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .platform-card {
                padding: 14px;
            }
        }
    </style>
</head>

<body>

<header class="platform-header">
    <strong>1MA Digital</strong>
    <div style="font-size: 13px; color: #aaa">
        Platform Console
    </div>
</header>

<main class="platform-container">

    <span class="platform-status">
        Developer · Read-only
    </span>

    <h1 style="font-size: 28px; margin: 16px 0 6px">
        System Overview
    </h1>

    <p class="platform-muted">
        Independent technical monitoring.
        Academy business access is restricted.
    </p>

    <section class="platform-grid">

        @foreach ([
            'System Health',
            'Database Health',
            'Error Monitoring',
            'Queue Status',
            'Scheduler',
            'Backups',
            'Security',
            'Performance',
        ] as $module)

            <article class="platform-card">

                <h2 style="font-weight: 600">
                    {{ $module }}
                </h2>

                <p class="platform-muted"
                   style="margin-top: 12px">
                    Not connected
                </p>

            </article>

        @endforeach

    </section>

    <section class="platform-card">

        <h2 style="font-weight: 600">
            Switch Identity
        </h2>

        <p class="platform-muted">
            Leave the technical platform and return
            to account role selection.
        </p>

        <form method="POST"
              action="{{ route('platform.leave') }}">

            @csrf

            <label for="platform-password"
                   style="display: block; margin-top: 14px">
                Confirm password
            </label>

            <input id="platform-password"
                   class="platform-input"
                   type="password"
                   name="password"
                   autocomplete="current-password"
                   maxlength="72"
                   required>

            @error('password')
                <p role="alert" style="color: #df2029">
                    {{ $message }}
                </p>
            @enderror

            <div>
                <button class="platform-button"
                        type="submit">
                    Leave Platform
                </button>
            </div>

        </form>

        <form method="POST"
              action="{{ route('logout') }}">

            @csrf

            <button type="submit"
                    class="platform-logout">
                Sign out
            </button>

        </form>

    </section>

</main>

</body>
</html>
