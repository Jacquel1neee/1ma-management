@extends('academy.attendance.layout')

@section('academy-content')

<a href="{{ route('academy.teaching.index') }}">
    ← Teaching Attendance
</a>

<h1>{{ $role === 'owner' ? 'Payroll Settlement' : 'My Payroll' }}</h1>

<p>{{ $academy->name }}</p>

<form method="GET"
      action="{{ route('academy.operations.payroll') }}">
    <input name="month"
           type="month"
           value="{{ $month }}"
           required>

    <button type="submit">View month</button>
</form>

<section class="dashboard-panel panel">
    <h2>Approved unpaid salary</h2>

    @forelse ($unpaid as $item)
        <article class="dashboard-panel panel">
            <div class="row">
                <div>
                    <strong>{{ $item->coach_name }}</strong>

                    <p>{{ $item->class_count }} classes</p>
                </div>

                <strong>
                    {{ $item->currency }}
                    {{ number_format($item->total_minor / 100, 2) }}
                </strong>
            </div>

            @if ($role === 'owner')
                <form method="POST"
                      action="{{ route('academy.operations.settle') }}">
                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $academy->id }}">

                    <input type="hidden"
                           name="coach_profile_id"
                           value="{{ $item->coach_profile_id }}">

                    <input type="hidden"
                           name="currency"
                           value="{{ $item->currency }}">

                    <input type="hidden"
                           name="month"
                           value="{{ $month }}">

                    <div class="form-actions">
                        <label>
                            Actual payment date
                            <input type="date"
                                   name="paid_on"
                                   required>
                        </label>

                        <label>
                            Payment reference
                            <input name="payment_reference"
                                   maxlength="120"
                                   required>
                        </label>

                        <label>
                            <input type="checkbox" required>
                            I confirm this payment has already been made.
                        </label>

                        <button type="submit">
                            Record payment
                        </button>
                    </div>
                </form>
            @endif
        </article>
    @empty
        <p>No approved unpaid classes.</p>
    @endforelse

    <p class="muted">
        Recording payment does not transfer money.
        The amount is calculated from approved, unpaid classes.
    </p>
</section>

<section class="dashboard-panel panel">
    <h2>Payment history</h2>

    @forelse ($history as $item)
        <article class="dashboard-panel panel">
            <div class="row">
                <strong>{{ $item->coach_name }}</strong>

                <strong class="present">
                    {{ $item->currency }}
                    {{ number_format($item->total_minor / 100, 2) }}
                </strong>
            </div>

            <p>
                Paid on: {{ $item->paid_on }}
            </p>

            <p class="muted">
                Reference: {{ $item->payment_reference }}
            </p>
        </article>
    @empty
        <p>No payments recorded.</p>
    @endforelse

    {{ $history->links() }}
</section>

@endsection
