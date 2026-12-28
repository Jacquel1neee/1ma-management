@extends('layouts.management')

@section('title', 'Membership | 1MA Digital')

@section('content')
<div class="academy-workspace space-y-6">

    <div>
        <h1 class="text-2xl font-semibold">Membership</h1>
        <p>{{ $academy->name }} · {{ $today }}</p>
    </div>

    @if(session('membership_saved'))
        <div role="status">
            Membership operation completed.
        </div>
    @endif

    @if($errors->any())
        <div role="alert">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Membership Plans</h2>

        <form method="POST"
              action="{{ route('academy.memberships.change') }}"
              class="grid gap-3 sm:grid-cols-2">
            @csrf

            <input type="hidden" name="organization_id"
                   value="{{ $academy->id }}">

            <input type="hidden" name="operation"
                   value="create_plan">

            <label>
                Plan name
                <input class="w-full rounded border p-2"
                       name="name" required maxlength="120">
            </label>

            <label>
                Billing mode
                <select class="w-full rounded border p-2"
                        name="billing_mode" required>
                    <option value="calendar">Calendar month</option>
                    <option value="rolling">Rolling month</option>
                </select>
            </label>

            <label>
                Monthly fee ({{ $academy->currency }})
                <input class="w-full rounded border p-2"
                       name="monthly_fee"
                       inputmode="decimal" required>
            </label>

            <label>
                Registration fee ({{ $academy->currency }})
                <input class="w-full rounded border p-2"
                       name="registration_fee"
                       inputmode="decimal" required>
            </label>

            <button class="rounded border px-4 py-2"
                    type="submit">
                Create plan
            </button>
        </form>

        @foreach($plans as $plan)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded border p-3">
                <div>
                    <strong>{{ $plan->name }}</strong>
                    <p>
                        {{ $plan->billing_mode }} ·
                        {{ $plan->currency }}
                        {{ number_format($plan->monthly_fee_minor / 100, 2) }}
                        / month
                    </p>
                    <p>{{ $plan->is_active ? 'Active' : 'Disabled' }}</p>
                </div>

                @if($plan->is_active)
                    <form method="POST"
                          action="{{ route('academy.memberships.change') }}">
                        @csrf
                        <input type="hidden" name="organization_id"
                               value="{{ $academy->id }}">
                        <input type="hidden" name="operation"
                               value="disable_plan">
                        <input type="hidden" name="plan_id"
                               value="{{ $plan->id }}">
                        <button type="submit"
                                class="rounded border px-3 py-2">
                            Disable
                        </button>
                    </form>
                @endif
            </div>
        @endforeach
    </section>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Enroll Student</h2>

        <form method="POST"
              action="{{ route('academy.memberships.change') }}"
              class="grid gap-3 sm:grid-cols-2">
            @csrf

            <input type="hidden" name="organization_id"
                   value="{{ $academy->id }}">
            <input type="hidden" name="operation"
                   value="enroll">

            <label>
                Student
                <select name="student_id" required
                        class="w-full rounded border p-2">
                    <option value="">Select student</option>
                    @foreach($students as $student)
                        <option value="{{ $student->id }}">
                            {{ $student->student_code }} —
                            {{ $student->name }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                Plan
                <select name="plan_id" required
                        class="w-full rounded border p-2">
                    <option value="">Select plan</option>
                    @foreach($plans->where('is_active', true) as $plan)
                        <option value="{{ $plan->id }}">
                            {{ $plan->name }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                Payment due in days
                <input type="number" name="due_days"
                       min="0" max="90" required
                       class="w-full rounded border p-2">
            </label>

            <button type="submit"
                    class="rounded border px-4 py-2">
                Enroll and issue invoice
            </button>
        </form>
    </section>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Student Memberships</h2>

        @forelse($memberships as $membership)
            <article class="space-y-3 rounded border p-4">
                <strong>{{ $membership->student_name }}</strong>

                <p>
                    {{ $membership->student_code }} ·
                    {{ $membership->status }} ·
                    {{ $membership->billing_mode }}
                </p>

                <p>
                    Next billing:
                    {{ $membership->next_billing_on ?? 'Paused' }}
                </p>

                @foreach($balances[$membership->id] ?? [] as $currency => $balance)
                    <p>
                        Outstanding: {{ $currency }}
                        {{ number_format($balance['outstanding_minor'] / 100, 2) }}
                    </p>
                    <p>
                        Overdue: {{ $currency }}
                        {{ number_format($balance['overdue_minor'] / 100, 2) }}
                    </p>
                @endforeach

                <div class="flex flex-wrap gap-3">
                    @if($membership->status === 'active')
                        <form method="POST"
                              action="{{ route('academy.memberships.change') }}">
                            @csrf
                            <input type="hidden" name="organization_id"
                                   value="{{ $academy->id }}">
                            <input type="hidden" name="membership_id"
                                   value="{{ $membership->id }}">
                            <input type="hidden" name="operation"
                                   value="pause">
                            <button type="submit"
                                    class="rounded border px-3 py-2">
                                Pause
                            </button>
                        </form>
                    @endif

                    @if($membership->status === 'paused' ||
                        ($membership->status === 'active' &&
                         $membership->next_billing_on &&
                         $membership->next_billing_on <= $today))

                        <form method="POST"
                              action="{{ route('academy.memberships.change') }}"
                              class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input type="hidden" name="organization_id"
                                   value="{{ $academy->id }}">
                            <input type="hidden" name="membership_id"
                                   value="{{ $membership->id }}">
                            <input type="hidden" name="operation"
                                   value="{{ $membership->status === 'paused' ? 'resume' : 'issue' }}">
                            <input type="hidden" name="expected_cursor"
                                   value="{{ $membership->next_billing_on }}">

                            <label>
                                Due days
                                <input type="number" name="due_days"
                                       min="0" max="90" required
                                       class="w-24 rounded border p-2">
                            </label>

                            <button type="submit"
                                    class="rounded border px-3 py-2">
                                {{ $membership->status === 'paused' ? 'Resume' : 'Issue invoice' }}
                            </button>
                        </form>
                    @endif
                </div>
            </article>
        @empty
            <p>No memberships yet.</p>
        @endforelse

        {{ $memberships->links() }}
    </section>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Invoices</h2>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="p-2 text-left">Invoice</th>
                        <th class="p-2 text-left">Period</th>
                        <th class="p-2 text-left">Due date</th>
                        <th class="p-2 text-right">Total</th>
                        <th class="p-2 text-left">Status</th>
                    </tr>
                </thead>

                <tbody>
                    @foreach($invoices as $invoice)
                        <tr class="border-b">
                            <td class="p-2">{{ $invoice->invoice_number }}</td>
                            <td class="p-2">
                                {{ $invoice->period_start }} —
                                {{ $invoice->period_end }}
                            </td>
                            <td class="p-2">{{ $invoice->due_on }}</td>
                            <td class="p-2 text-right">
                                {{ $invoice->currency }}
                                {{ number_format($invoice->total_minor / 100, 2) }}
                            </td>
                            <td class="p-2">{{ $invoice->status }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $invoices->links() }}
    </section>

</div>
@endsection
