@extends('academy.attendance.layout')

@section('academy-content')

<a href="{{ route('academy.attendance.index') }}">
    ← Student Attendance
</a>

<h1>{{ $student->name }}</h1>
<p>{{ $student->student_code }}</p>

<section class="dashboard-panel panel">
    <h2>Attendance history</h2>

    <div class="row">
        @foreach (['present', 'late', 'absent', 'void'] as $state)
            <div>
                <strong>{{ $counts->get($state, 0) }}</strong>
                <p>{{ ucfirst($state) }}</p>
            </div>
        @endforeach
    </div>
</section>

@forelse ($records as $record)
    <article class="dashboard-panel panel">
        <div class="row">
            <strong>{{ $record->title }}</strong>

            <span class="badge {{ $record->status }}">
                {{ ucfirst($record->status) }}
            </span>
        </div>

        <p class="muted">
            {{ \Carbon\CarbonImmutable::parse($record->starts_at_utc, 'UTC')->setTimezone($academy->timezone)->format('d M Y H:i') }}
        </p>

        @if ($record->correction_reason)
            <p>{{ $record->correction_reason }}</p>
        @endif
    </article>
@empty
    <p>No attendance records.</p>
@endforelse

{{ $records->links() }}

@endsection
