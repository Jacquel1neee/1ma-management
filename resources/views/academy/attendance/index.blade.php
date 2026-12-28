@extends('academy.attendance.layout')

@section('academy-content')

<a href="{{ route('academy.coaching.index') }}">
    ← Coach &amp; Class Management
</a>

<h1>Student Attendance</h1>

<p class="muted">
    {{ $academy->name }} · {{ ucfirst($role) }}
</p>

<form method="GET"
      action="{{ route('academy.attendance.index') }}">
    <label>
        Month
        <input type="month"
               name="month"
               value="{{ $month }}"
               required>
    </label>

    <button type="submit">View classes</button>
</form>

@if ($role === 'owner')
    <section class="dashboard-panel panel">
        <h2>Correction Settings</h2>

        <form method="POST"
              action="{{ route('academy.attendance.policy') }}">
            @csrf

            <input type="hidden"
                   name="organization_id"
                   value="{{ $academy->id }}">

            <label>
                Correction window after class ends

                <input
                    type="number"
                    name="correction_days"
                    min="1"
                    max="90"
                    value="{{ $correctionDays }}"
                    required>

                days
            </label>

            <button type="submit">
                Save settings
            </button>
        </form>
    </section>
@endif

@forelse ($sessions as $session)
    <article class="dashboard-panel panel row">
        <div>
            <h3>{{ $session->title }}</h3>

            <p class="muted">
                {{ \Carbon\CarbonImmutable::parse($session->starts_at_utc, 'UTC')->setTimezone($academy->timezone)->format('d M Y H:i') }}
            </p>

            <span class="badge">
                {{ ucfirst($session->status) }}
            </span>
        </div>

        <a href="{{ route('academy.attendance.roster', $session->id) }}">
            Open attendance →
        </a>
    </article>
@empty
    <p>No classes available in this month.</p>
@endforelse

@if ($sessions->hasPages())
    {{ $sessions->links() }}
@endif

@endsection
