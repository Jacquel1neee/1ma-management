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
    <h2>Approved salary awaiting obligation</h2>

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
                        <button type="submit">
                            Generate salary obligation
                        </button>
                    </div>
                </form>
            @endif
        </article>
    @empty
        <p>No approved unpaid classes.</p>
    @endforelse

    <p class="muted">
        Generating an obligation does not record a payment.
        Payment is recorded only after the recipient confirms receipt.
    </p>
</section>

<section class="dashboard-panel panel">
    <h2>Historical payroll settlements</h2>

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


<section class="panel">
    <h2>Generated salary obligations</h2>
    @if ($payrollObligations['ready'])
        <p>
            <a href="{{ route('academy.operations.outgoing.index') }}">
                Open Outgoing Payments
            </a>
        </p>
    @endif


    <p>
        Salary is counted as paid only after the recipient
        confirms actual receipt.
    </p>

    @if (!$payrollObligations['ready'])
        <p>Salary payment workspace is not yet activated.</p>
    @else
        <div class="overflow-x-auto">
            <table>
                <thead>
                    <tr>
                        <th>Obligation</th>
                        <th>Recipient</th>
                        <th>Total</th>
                        <th>Confirmed</th>
                        <th>Outstanding</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($payrollObligations['items'] as $obligation)
                        <tr>
                            <td>
                                {{ $obligation->obligation_number }}
                                <small>{{ $obligation->issued_on }}</small>
                            </td>
                            <td>{{ $obligation->recipient_name }}</td>
                            <td>
                                {{ $obligation->currency }}
                                {{ number_format($obligation->total_minor / 100, 2) }}
                            </td>
                            <td>
                                {{ $obligation->currency }}
                                {{ number_format($obligation->confirmed_minor / 100, 2) }}
                            </td>
                            <td>
                                {{ $obligation->currency }}
                                {{ number_format($obligation->outstanding_minor / 100, 2) }}
                            </td>
                            <td>{{ $obligation->display_status }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">
                                No salary obligations for this month.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $payrollObligations['items']->links() }}
    @endif
</section>

@endsection
