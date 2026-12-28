<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">

    <title>{{ $academy->name }} — Teaching Attendance</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        :root {
            color-scheme: light dark;
            font-family: system-ui, sans-serif;
        }

        body {
            margin: 0;
            background: Canvas;
            color: CanvasText;
        }

        main {
            width: min(1000px, calc(100% - 32px));
            margin: 30px auto;
        }

        .panel {
            border: 1px solid #8885;
            border-radius: 14px;
            padding: 18px;
            margin: 18px 0;
        }

        .row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 12px;
            justify-content: space-between;
        }

        .muted {
            opacity: .7;
        }

        .amount {
            font-size: 24px;
            font-weight: 700;
        }

        input,
        textarea,
        select,
        button {
            padding: 12px;
            border-radius: 8px;
            font: inherit;
            box-sizing: border-box;
        }

        textarea {
            width: 100%;
            border: 1px solid #8888;
        }

        button {
            border: 0;
            background: #202020;
            color: white;
            cursor: pointer;
        }

        form {
            margin-top: 12px;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border: 1px solid #8885;
            border-radius: 8px;
            font-size: 13px;
        }

        .approved {
            color: #15803d;
        }

        .pending {
            color: #a16207;
        }

        .rejected {
            color: #b91c1c;
        }
    </style>
</head>
<body>
<main>
    <a href="{{ route('academy.coaching.index') }}">
        ← Coach &amp; Class Management
    </a>

    <h1>Teaching Attendance</h1>

    <p class="muted">
        {{ $academy->name }} · {{ ucfirst($role) }}
    </p>

    <form method="GET"
          action="{{ route('academy.teaching.index') }}">
        <label>
            Month
            <input name="month"
                   type="month"
                   value="{{ $month }}"
                   required>
        </label>

        <button type="submit">View</button>
    </form>

    @if (session('status'))
        <p role="status" class="panel">
            {{ session('status') }}
        </p>
    @endif

    @if ($errors->any())
        <div role="alert" class="panel rejected">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (in_array($role, ['owner', 'coach'], true))
        <section class="panel">
            <h2>Approved Payroll</h2>

            @forelse ($payroll as $item)
                <div class="row">
                    <div>
                        <strong>{{ $item->coach_name }}</strong>

                        <p class="muted">
                            {{ $item->approved_classes }}
                            approved classes
                        </p>
                    </div>

                    <div class="amount">
                        {{ $item->currency }}
                        {{ number_format($item->total_minor / 100, 2) }}
                    </div>
                </div>
            @empty
                <p>No approved teaching records.</p>
            @endforelse

            <p class="muted">
                Approved amount only. This does not indicate
                that payment has been made.
            </p>
        </section>
    @endif

    @forelse ($sessions as $session)
        @php
            $state = $session->teaching_status ?? 'not submitted';

            $start = \Carbon\CarbonImmutable::parse(
                $session->starts_at_utc,
                'UTC'
            );

            $end = \Carbon\CarbonImmutable::parse(
                $session->ends_at_utc,
                'UTC'
            );

            $now = \Carbon\CarbonImmutable::now('UTC');
        @endphp

        <article class="panel">
            <div class="row">
                <h2>{{ $session->title }}</h2>

                <span class="status {{ $state }}">
                    {{ ucfirst($state) }}
                </span>
            </div>

            <p>{{ $session->coach_name }}</p>

            <p class="muted">
                {{ $start->setTimezone($academy->timezone)->format('d M Y H:i') }}
                —
                {{ $end->setTimezone($academy->timezone)->format('H:i') }}
            </p>

            @if ($session->class_status === 'cancelled')
                <p class="rejected">Class cancelled</p>
            @endif

            @if ($session->is_correction)
                <p>Correction request</p>
            @endif

            @if ($session->correction_reason)
                <p>
                    Check-in reason:
                    {{ $session->correction_reason }}
                </p>
            @endif

            @if ($session->review_reason)
                <p>
                    Review reason:
                    {{ $session->review_reason }}
                </p>
            @endif

            @if (in_array($role, ['owner', 'coach'], true))
                <p>
                    Scheduled rate:
                    {{ $session->currency }}
                    {{ number_format($session->rate_snapshot_minor / 100, 2) }}
                </p>
            @endif

            @if ($role === 'coach'
                && $session->class_status === 'scheduled'
                && $now->greaterThanOrEqualTo($start)
                && in_array($state, ['not submitted', 'rejected'], true))

                <form method="POST"
                      action="{{ route('academy.teaching.submit', $session->id) }}">
                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $academy->id }}">

                    <label>
                        Correction reason, if applicable

                        <textarea
                            name="reason"
                            maxlength="500"
                            rows="2"
                            @required($now->greaterThanOrEqualTo($end) || $state === 'rejected')
                        ></textarea>
                    </label>

                    <button type="submit">
                        {{ $now->greaterThanOrEqualTo($end) || $state === 'rejected'
                            ? 'Submit correction'
                            : 'Check in' }}
                    </button>
                </form>
            @endif

            @if ($role === 'owner'
                && $state === 'pending'
                && $session->class_status === 'scheduled'
                && $now->greaterThanOrEqualTo($end))

                <form method="POST"
                      action="{{ route('academy.teaching.review', $session->id) }}">
                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $academy->id }}">

                    <label>
                        Review notes / rejection reason

                        <textarea name="reason"
                                  maxlength="500"
                                  rows="2"></textarea>
                    </label>

                    <button type="submit"
                            name="decision"
                            value="approved">
                        Approve
                    </button>

                    <button type="submit"
                            name="decision"
                            value="rejected">
                        Reject
                    </button>
                </form>
            @endif
        </article>
    @empty
        <section class="panel">
            No classes in this month.
        </section>
    @endforelse

    @if ($sessions->hasPages())
        {{ $sessions->links() }}
    @endif
</main>
</body>
</html>
