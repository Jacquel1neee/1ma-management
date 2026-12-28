@extends('academy.attendance.layout')

@section('academy-content')

<a href="{{ route('academy.coaching.index') }}">
    ← Coach &amp; Class Management
</a>

<h1>Schedule Operations</h1>

<p>{{ $academy->name }} · {{ $academy->timezone }}</p>

<section class="dashboard-panel panel">
    <h2>Weekly recurring classes</h2>

    <form method="POST"
          action="{{ route('academy.operations.repeat') }}">
        @csrf

        <input type="hidden"
               name="organization_id"
               value="{{ $academy->id }}">

        <div class="form-actions">
            <label>
                Class name
                <input name="title" maxlength="120" required>
            </label>

            <label>
                Coach
                <select name="coach_profile_id" required>
                    @foreach ($coaches as $coach)
                        <option value="{{ $coach->id }}">
                            {{ $coach->name }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                First class start
                <input type="datetime-local"
                       name="starts_at"
                       required>
            </label>

            <label>
                First class end
                <input type="datetime-local"
                       name="ends_at"
                       required>
            </label>

            <label>
                Number of weekly classes
                <input type="number"
                       name="weeks"
                       min="1"
                       max="12"
                       value="4"
                       required>
            </label>

            <button type="submit">Generate weekly classes</button>
        </div>
    </form>

    <p class="muted">
        Creates individual sessions at the same local time
        each week. Conflicting sessions or closures reject
        the entire batch.
    </p>
</section>

<section class="dashboard-panel panel">
    <h2>Public holidays &amp; academy closures</h2>

    <p class="muted">
        Public holidays do not automatically close the academy.
        You may schedule classes normally unless a closure has
        been explicitly created for that date.
    </p>

    <form method="POST"
          action="{{ route('academy.operations.close') }}">
        @csrf

        <input type="hidden"
               name="organization_id"
               value="{{ $academy->id }}">

        <div class="form-actions">
            <label>
                Closure date
                <input type="date" name="date" required>
            </label>

            <label>
                Reason
                <input name="reason"
                       maxlength="200"
                       placeholder="Public Holiday"
                       required>
            </label>

            <p class="muted">
                This cancels eligible future classes overlapping
                the selected day, except for explicitly retained classes.
            </p>

            <fieldset>
                <legend>Keep selected classes open</legend>

                <p class="muted">
                    Select only classes overlapping the closure date.
                    Leave all unchecked to close the entire day.
                </p>

                @foreach ($upcoming as $session)
                    <label>
                        <input type="checkbox"
                               name="keep_session_ids[]"
                               value="{{ $session->id }}">
                        {{ $session->title }}
                        —
                        {{ \Carbon\CarbonImmutable::parse($session->starts_at_utc, 'UTC')->setTimezone($academy->timezone)->format('d M Y H:i') }}
                    </label>
                @endforeach
            </fieldset>

            <label>
                <input type="checkbox" required>
                Confirm date closure and eligible class cancellation
            </label>

            <button type="submit">Close date</button>
        </div>
    </form>

    @foreach ($closures as $closure)
        <div class="dashboard-panel panel">
            <strong>{{ $closure->closure_date }}</strong>

            <p>{{ $closure->reason }}</p>

            <span class="badge">
                {{ $closure->is_active ? 'Closed' : 'Reopened' }}
            </span>

            @if ($closure->is_active)
                <form method="POST"
                      action="{{ route('academy.operations.reopen', $closure->id) }}">
                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $academy->id }}">

                    <button type="submit">Reopen date</button>
                </form>
            @endif
        </div>
    @endforeach

    {{ $closures->links() }}
</section>

<section class="dashboard-panel panel">
    <h2>Create a holiday exception class</h2>

    <p class="muted">
        Create one additional class on an explicitly closed date.
        The academy closure itself remains active.
    </p>

    <form method="POST"
          action="{{ route('academy.operations.exception') }}">
        @csrf

        <input type="hidden"
               name="organization_id"
               value="{{ $academy->id }}">

        <div class="form-actions">

            <label>
                Class name
                <input name="title" maxlength="120" required>
            </label>

            <label>
                Coach
                <select name="coach_profile_id" required>
                    @foreach ($coaches as $coach)
                        <option value="{{ $coach->id }}">
                            {{ $coach->name }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                Class start
                <input type="datetime-local"
                       name="starts_at"
                       required>
            </label>

            <label>
                Class end
                <input type="datetime-local"
                       name="ends_at"
                       required>
            </label>

            <label>
                Exception reason
                <input name="exception_reason"
                       maxlength="200"
                       placeholder="Selected holiday training"
                       required>
            </label>

            <button type="submit">
                Create exception class
            </button>

        </div>
    </form>
</section>

<section class="dashboard-panel panel">
    <h2>Reschedule class</h2>

    <form method="POST"
          action="{{ route('academy.operations.reschedule') }}">
        @csrf

        <input type="hidden"
               name="organization_id"
               value="{{ $academy->id }}">

        <div class="form-actions">
            <label>
                Original class
                <select name="session_id" required>
                    @foreach ($upcoming as $session)
                        <option value="{{ $session->id }}">
                            {{ $session->title }}
                            —
                            {{ \Carbon\CarbonImmutable::parse($session->starts_at_utc, 'UTC')->setTimezone($academy->timezone)->format('d M H:i') }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                Replacement class name
                <input name="title" maxlength="120" required>
            </label>

            <label>
                Coach
                <select name="coach_profile_id" required>
                    @foreach ($coaches as $coach)
                        <option value="{{ $coach->id }}">
                            {{ $coach->name }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                New start
                <input type="datetime-local"
                       name="starts_at"
                       required>
            </label>

            <label>
                New end
                <input type="datetime-local"
                       name="ends_at"
                       required>
            </label>

            <label>
                Reason
                <input name="reason"
                       maxlength="200"
                       required>
            </label>

            <button type="submit">Create replacement class</button>
        </div>
    </form>

    <p class="muted">
        The original class is cancelled and linked with its
        replacement. The new class uses its assigned coach's
        current rate.
    </p>
</section>

@endsection
