@php
    $academyAppearance = app(
        \App\Services\AcademyAppearanceService::class
    )->resolve(request());
@endphp

<!DOCTYPE html>
<html lang="{{ $academyAppearance['locale'] === 'zh' ? 'zh-CN' : 'en' }}" data-theme="light">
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

<body class="management-body"
      style="--brand: {{ $academyAppearance['primary_color'] }}; --brand-hover: {{ $academyAppearance['hover_color'] }}; --brand-secondary: {{ $academyAppearance['secondary_color'] }};">

    <div class="management-shell">

        <x-management.sidebar />

        <div class="management-workspace">

            <x-management.header />

            <x-management.academy-switcher />

            <main class="management-content"
                  id="main-content">

                @yield('content')

            </main>

            <footer class="management-footer">
                &copy; {{ date('Y') }} {{ $academyAppearance['footer_name'] }}
                <span>Powered by 1MA Digital</span>
            </footer>

        </div>

        <x-management.mobile-nav />

    </div>

    @livewireScripts

</body>
</html>
