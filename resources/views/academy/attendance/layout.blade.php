<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <meta name="robots" content="noindex, nofollow">

    <title>{{ $academy->name }} — Attendance</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        :root {
            color-scheme: light dark;
            font-family: system-ui, sans-serif;
        }

        body {
            background: Canvas;
            color: CanvasText;
            margin: 0;
        }

        main {
            width: min(950px, calc(100% - 32px));
            margin: 28px auto;
        }

        .panel {
            border: 1px solid #8885;
            border-radius: 12px;
            padding: 18px;
            margin: 18px 0;
        }

        .row {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
        }

        .muted {
            opacity: .7;
        }

        input:not([type=checkbox]),
        select,
        textarea,
        button {
            padding: 10px;
            font: inherit;
            border-radius: 8px;
            box-sizing: border-box;
        }

        button {
            border: 0;
            background: #202020;
            color: white;
            cursor: pointer;
        }

        .student {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 0;
            border-bottom: 1px solid #8884;
        }

        .student input {
            width: 20px;
            height: 20px;
        }

        .student-info {
            flex: 1;
        }

        .badge {
            border: 1px solid #8885;
            border-radius: 8px;
            padding: 5px 8px;
            font-size: 13px;
        }

        .present {
            color: #15803d;
        }

        .absent {
            color: #b91c1c;
        }

        .late {
            color: #a16207;
        }

        textarea {
            width: 100%;
        }

        .form-actions {
            display: grid;
            gap: 10px;
            margin-top: 18px;
        }
    </style>
</head>
<body>
<main>
    @if (session('status'))
        <div class="panel" role="status">
            {{ session('status') }}
        </div>
    @endif

    @if ($errors->any())
        <div class="panel absent" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @yield('content')
</main>
</body>
</html>
