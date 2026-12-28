@extends('academy.attendance.layout')

@section('academy-content')

<a href="{{ route('academy.attendance.index') }}">
    ← Class attendance
</a>

<h1>{{ $session->title }}</h1>

<p class="muted">
    {{ $academy->name }}
    · {{ \Carbon\CarbonImmutable::parse($session->starts_at_utc, 'UTC')->setTimezone($academy->timezone)->format('d M Y H:i') }}
</p>

<p>
    Correction deadline:
    {{ $deadline->format('d M Y H:i') }}
</p>

@if (!$canEdit)
    <p class="dashboard-panel panel">Attendance is read-only.</p>
@endif

@if ($ownerOverride)
    <p class="dashboard-panel panel">
        Correction window expired.
        Owner override requires a reason.
    </p>
@endif

<form method="GET"
      action="{{ route('academy.attendance.roster', $session->id) }}">
    <input name="search"
           value="{{ $search }}"
           placeholder="Student name or ID">

    <button type="submit">Search</button>
</form>

<form method="POST"
      action="{{ route('academy.attendance.save', $session->id) }}"
      class="dashboard-panel panel">

    @csrf

    <input type="hidden"
           name="organization_id"
           value="{{ $academy->id }}">

    @if ($canEdit && $students->count())
        <label>
            <input type="checkbox"
                   id="select-current-page">

            Select all students on this page
        </label>
    @endif

    @forelse ($students as $student)
        @php
            $existing = $attendance->get($student->id);
            $state = $existing?->status ?? 'unmarked';
        @endphp

        <label class="student">
            @if ($canEdit)
                <input
                    type="checkbox"
                    name="student_ids[]"
                    value="{{ $student->id }}"
                    class="student-checkbox">
            @endif

            <span class="student-info">
                <strong>
                    @if ($role !== 'coach' || $existing)
                        <a href="{{ route('academy.operations.history', $student->id) }}">
                            {{ $student->name }}
                        </a>
                    @else
                        {{ $student->name }}
                    @endif
                </strong>

                <span class="muted">
                    {{ $student->student_code }}
                </span>

                @if ($existing?->correction_reason)
                    <span class="muted">
                        — {{ $existing->correction_reason }}
                    </span>
                @endif
            </span>

            <span class="badge {{ $state }}">
                {{ ucfirst($state) }}
            </span>
        </label>
    @empty
        <p>No matching students.</p>
    @endforelse

    @if ($canEdit && $students->count())
        <div class="form-actions">
            <label>
                Attendance status

                <select name="status" required>
                    <option value="present">Present</option>
                    <option value="absent">Absent</option>
                    <option value="late">Late</option>
                    <option value="void">Void record</option>
                </select>
            </label>

            <label>
                Correction reason, if applicable

                <textarea name="reason"
                          maxlength="500"
                          rows="2"></textarea>
            </label>

            <button type="submit">
                Save selected attendance
            </button>
        </div>
    @endif
</form>

@if ($students->hasPages())
    {{ $students->links() }}
@endif

<script>
    const selectAll = document.getElementById(
        'select-current-page'
    );

    if (selectAll) {
        const students = document.querySelectorAll(
            '.student-checkbox'
        );

        selectAll.addEventListener('change', () => {
            students.forEach(student => {
                student.checked = selectAll.checked;
            });
        });

        students.forEach(student => {
            student.addEventListener('change', () => {
                const checked = [...students]
                    .filter(item => item.checked).length;

                selectAll.checked =
                    checked === students.length;

                selectAll.indeterminate =
                    checked > 0 && checked < students.length;
            });
        });
    }
</script>

@endsection
