@extends('layouts.management')

@section('title', 'Teaching Records | 1MA Digital')

@section('content')

<div class="academy-workspace">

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
        <p role="status" class="dashboard-panel panel">
            {{ session('status') }}
        </p>
    @endif

    @if ($errors->any())
        <div role="alert" class="dashboard-panel panel rejected">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (in_array($role, ['owner', 'coach'], true))
        <section class="dashboard-panel panel">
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

        <article class="dashboard-panel panel">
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
        <section class="dashboard-panel panel">
            No classes in this month.
        </section>
    @endforelse

    @if ($sessions->hasPages())
        {{ $sessions->links() }}
    @endif

</div>

@endsection
