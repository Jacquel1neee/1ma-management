<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#ffffff">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', '1MA Digital')</title>

    <script>
        try {
            const theme = localStorage.getItem('1ma-theme');
            document.documentElement.dataset.theme =
                theme === 'dark' || theme === 'light'
                    ? theme
                    : (matchMedia('(prefers-color-scheme: dark)').matches
                        ? 'dark' : 'light');
        } catch {
            document.documentElement.dataset.theme = 'light';
        }
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="auth-body">

    <main class="auth-container">

        <div class="auth-toolbar">
            <button type="button" id="language-toggle"
                    class="toolbar-button">
                中文
            </button>

            <button type="button" id="theme-toggle"
                    class="toolbar-button"
                    aria-label="Toggle color theme">
                ☾
            </button>
        </div>

        <div class="auth-brand">
            <img src="{{ asset('images/branding/logo-light-normalized.png') }}"
                 class="brand-logo logo-light"
                 alt="One Martial Art">

            <img src="{{ asset('images/branding/logo-dark-normalized.png') }}"
                 class="brand-logo logo-dark"
                 alt="One Martial Art">

            <p class="brand-motto">
                ONE TEAM. ONE DREAM.
            </p>
        </div>

        @yield('content')

        <footer class="auth-footer">
            <p>© {{ date('Y') }} One Martial Art</p>
            <p>Powered by 1MA Digital</p>
        </footer>

    </main>

</body>
</html>
