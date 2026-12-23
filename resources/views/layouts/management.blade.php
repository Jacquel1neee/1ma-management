<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1, viewport-fit=cover">

    <meta name="csrf-token" content="{{ csrf_token() }}">

    <meta name="theme-color" content="#f5f5f7">

    <title>@yield('title', 'Management | 1MA Digital')</title>

    <script>
        try {
            document.documentElement.dataset.theme =
                localStorage.getItem('1ma-theme') ||
                (window.matchMedia('(prefers-color-scheme: dark)').matches
                    ? 'dark'
                    : 'light');
        } catch (error) {}
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    @livewireStyles
</head>

<body class="management-body">

    <div class="management-shell">

        <x-management.sidebar />

        <div class="management-workspace">

            <x-management.header />

            <main class="management-content"
                  id="main-content">

                @yield('content')

            </main>

            <footer class="management-footer">
                &copy; {{ date('Y') }} One Martial Art
                <span>Powered by 1MA Digital</span>
            </footer>

        </div>

        <x-management.mobile-nav />

    </div>

    @livewireScripts

</body>
</html>
