@extends('layouts.management')

@section('title', 'Coaches | 1MA Digital')

@section('content')

<div class="academy-workspace">


    <a href="{{ route('dashboard', ['skip_invitations' => 1]) }}">
        ← Dashboard
    </a>

    <h1>Coach &amp; Class Management</h1>

    @if (in_array($role, ['owner', 'admin'], true))
        <p>
            <a href="{{ route('academy.operations.schedule') }}">
                Weekly Classes, Holidays &amp; Rescheduling
            </a>
        </p>
    @endif

    @if (in_array($role, ['owner', 'coach'], true))
        <p>
            <a href="{{ route('academy.operations.payroll') }}">
                Payroll &amp; Payment History
            </a>
        </p>
    @endif


    <p>
        <a href="{{ route('academy.attendance.index') }}">
            Student Attendance
        </a>
    </p>


    <p>
        <a href="{{ route('academy.teaching.index') }}">
            Teaching Attendance
            @if (in_array($role, ['owner', 'coach'], true))
                &amp; Approved Payroll
            @endif
        </a>
    </p>


    <p class="muted">
        {{ $academy->name }} · {{ ucfirst($role) }}
    </p>

    @if (session('status'))
        <p class="notice" role="status">
            {{ session('status') }}
        </p>
    @endif

    @if ($errors->any())
        <div class="notice" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if ($role === 'owner')
        <section class="dashboard-panel panel">
            <h2>Coach profile</h2>

            <form method="POST"
                  action="{{ route('academy.coaching.coaches.save') }}">
                @csrf

                <input type="hidden"
                       name="organization_id"
                       value="{{ $academy->id }}">

                <div class="form-grid">
                    <label>
                        Coach account
                        <select name="user_id" required>
                            @foreach ($candidates as $candidate)
                                <option value="{{ $candidate['id'] }}">
                                    {{ $candidate['name'] }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        Grade / rank
                        <input name="grade"
                               maxlength="80">
                    </label>

                    <label>
                        Rate per class ({{ $academy->currency }})
                        <input name="rate"
                               type="number"
                               min="0"
                               max="99999.99"
                               step="0.01"
                               required>
                    </label>

                    <label>
                        Status
                        <select name="is_active">
                            <option value="1">Active</option>
                            <option value="0">Inactive</option>
                        </select>
                    </label>
                </div>

                <button type="submit">
                    Save coach profile
                </button>
            </form>

            <p class="muted">
                Create coach accounts through Staff Management first.
                Saving an existing coach updates the profile.
            </p>
        </section>
    @endif

    @if (in_array($role, ['owner', 'coach'], true))
        <section class="dashboard-panel panel">
            <h2>
                {{ $role === 'owner' ? 'Coach profiles' : 'My coach profile' }}
            </h2>

            <div class="scroll-table">
                <table>
                    <thead>
                        <tr>
                            @if ($role === 'owner')
                                <th>Coach</th>
                            @endif

                            <th>Grade</th>
                            <th>Rate per class</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>
                        @foreach ($profiles as $profile)
                            <tr>
                                @if ($role === 'owner')
                                    <td>{{ $profile->name }}</td>
                                @endif

                                <td>{{ $profile->grade ?? '—' }}</td>

                                <td>
                                    {{ $profile->currency }}
                                    {{ number_format($profile->rate_minor / 100, 2) }}
                                </td>

                                <td>
                                    {{ $profile->is_active ? 'Active' : 'Inactive' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if (in_array($role, ['owner', 'admin'], true))
        <section class="dashboard-panel panel">
            <h2>Schedule class</h2>

            <p class="muted">
                Academy timezone: {{ $academy->timezone }}
            </p>

            <form method="POST"
                  action="{{ route('academy.coaching.sessions.create') }}">
                @csrf

                <input type="hidden"
                       name="organization_id"
                       value="{{ $academy->id }}">

                <div class="form-grid">
                    <label>
                        Class name
                        <input name="title"
                               maxlength="120"
                               required>
                    </label>

                    <label>
                        Assigned coach
                        <select name="coach_profile_id" required>
                            @foreach ($scheduleCoaches as $coach)
                                <option value="{{ $coach->id }}">
                                    {{ $coach->name }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        Start
                        <input type="datetime-local"
                               name="starts_at"
                               required>
                    </label>

                    <label>
                        End
                        <input type="datetime-local"
                               name="ends_at"
                               required>
                    </label>
                </div>

                <button type="submit">Schedule class</button>
            </form>
        </section>
    @endif

    <section class="dashboard-panel panel">
        <h2>{{ $role === 'coach' ? 'My classes' : 'Class schedule' }}</h2>

        <div class="scroll-table">
            <table>
                <thead>
                    <tr>
                        <th>Class</th>
                        <th>Coach</th>
                        <th>Start</th>
                        <th>End</th>
                        <th>Status</th>

                        @if (in_array($role, ['owner', 'coach'], true))
                            <th>Scheduled rate</th>
                        @endif

                        @if (in_array($role, ['owner', 'admin'], true))
                            <th>Action</th>
                        @endif
                    </tr>
                </thead>

                <tbody>
                    @forelse ($sessions as $session)
                        <tr>
                            <td>{{ $session->title }}</td>

                            <td>{{ $session->coach_name }}</td>

                            <td>
                                {{ \Carbon\CarbonImmutable::parse($session->starts_at_utc, 'UTC')->setTimezone($academy->timezone)->format('d M Y H:i') }}
                            </td>

                            <td>
                                {{ \Carbon\CarbonImmutable::parse($session->ends_at_utc, 'UTC')->setTimezone($academy->timezone)->format('d M Y H:i') }}
                            </td>

                            <td>
                                {{ ucfirst($session->status) }}

                                @if ($session->status === 'cancelled'
                                    && $session->cancellation_reason)

                                    <div class="muted">
                                        {{ $session->cancellation_reason }}
                                    </div>

                                @endif
                            </td>

                            @if (in_array($role, ['owner', 'coach'], true))
                                <td>
                                    {{ $session->currency }}
                                    {{ number_format($session->rate_snapshot_minor / 100, 2) }}
                                </td>
                            @endif

                            @if (in_array($role, ['owner', 'admin'], true))
                                <td>
                                    @if ($session->status === 'scheduled')
                                        <form method="POST"
                                              action="{{ route('academy.coaching.sessions.cancel', $session->id) }}">
                                            @csrf

                                            <input type="hidden"
                                                   name="organization_id"
                                                   value="{{ $academy->id }}">

                                            <label>
                                                Cancellation reason
                                                <input
                                                    name="reason"
                                                    maxlength="200"
                                                    placeholder="e.g. Public Holiday">
                                            </label>

                                            <button type="submit">
                                                Cancel
                                            </button>
                                        </form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">No classes scheduled.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($sessions->hasPages())
            {{ $sessions->links() }}
        @endif
    </section>


</div>

@endsection
