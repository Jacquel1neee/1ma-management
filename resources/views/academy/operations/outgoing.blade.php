@extends('academy.attendance.layout')

@section('academy-content')

@if ($settlementOnly)
    <section class="panel mb-4" role="status">
        <h2>Historical Outgoing Settlement</h2>
        <p>
            Finance is disabled. Existing payment records
            and verified receipt settlement remain available.
            New obligations and transfer submissions are unavailable.
        </p>
    </section>
@endif


<nav class="flex flex-wrap gap-2 mb-4" aria-label="Payment workspace">
    @if(request()->attributes->get('active_role') === 'owner')
        <a href="{{ route('academy.payments.index') }}"
           class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium dark:border-gray-600">
            {{ __('Incoming Payments') }}
        </a>
    @endif

    <a href="{{ route('academy.operations.outgoing.index') }}"
       aria-current="page"
       class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white">
        {{ __('Outgoing Payments') }}
    </a>

    @if(in_array(request()->attributes->get('active_role'), ['owner', 'coach'], true)
        && app(\App\Services\AcademyModuleVisibility::class)->route(request(), 'academy.operations.payroll'))
        <a href="{{ route('academy.operations.payroll') }}"
           class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium dark:border-gray-600">
            {{ __('Payroll') }}
        </a>
    @endif
</nav>



<h1>Outgoing Payments</h1>

<p>{{ $academy->name }}</p>

@if (in_array($role, ['owner', 'coach'], true)
    && app(\App\Services\AcademyModuleVisibility::class)->route(request(), 'academy.operations.payroll'))
    <a href="{{ route('academy.operations.payroll') }}">
        Back to Payroll
    </a>
@endif

<p>
    Payments are transferred manually.
    Only actual receipt confirmation reduces the outstanding balance.
</p>

@if ($role === 'owner' && ! $settlementOnly)
<section class="panel">
    <h2>Create payment obligation</h2>

    <form method="POST"
          action="{{ route('academy.operations.outgoing.create') }}">
        @csrf

        <input type="hidden" name="organization_id"
               value="{{ $academy->id }}">

        <div class="form-actions">
            <label>
                Recipient
                <select name="recipient_user_id" required>
                    @foreach ($recipients as $recipient)
                        <option value="{{ $recipient->id }}">
                            {{ $recipient->name }}
                        </option>
                    @endforeach
                </select>
            </label>

            <label>
                Category
                <select name="category" required>
                    <option value="allowance">Allowance</option>
                    <option value="bonus">Bonus</option>
                    <option value="reimbursement">Reimbursement</option>
                </select>
            </label>

            <label>
                Description
                <input name="description" maxlength="200" required>
            </label>

            <label>
                Amount ({{ $academy->currency }})
                <input name="amount" inputmode="decimal" required>
            </label>

            <label>
                Due date
                <input name="due_on" type="date">
            </label>

            <button type="submit">Create obligation</button>
        </div>
    </form>
</section>
@endif

@forelse ($items as $item)
<section class="panel">
    <h2>{{ $item->obligation_number }}</h2>

    <p>{{ ucfirst($item->category) }} · {{ $item->recipient_name }}</p>
    <p>{{ $item->description }}</p>

    <div class="overflow-x-auto">
        <table>
            <thead>
                <tr>
                    <th>Total</th>
                    <th>Approved</th>
                    <th>Outstanding</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>
                        {{ $item->currency }}
                        {{ number_format($item->balance['total_minor'] / 100, 2) }}
                    </td>
                    <td>
                        {{ $item->currency }}
                        {{ number_format($item->balance['confirmed_minor'] / 100, 2) }}
                    </td>
                    <td>
                        {{ $item->currency }}
                        {{ number_format($item->balance['outstanding_minor'] / 100, 2) }}
                    </td>
                    <td>{{ ucfirst($item->status) }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    @if ($item->latest)
        <p>
            Latest submission:
            {{ __(['pending' => 'Pending', 'confirmed' => 'Approved', 'disputed' => 'Rejected'][$item->latest->status] ?? $item->latest->status) }}
            · {{ $item->currency }}
            {{ number_format($item->latest->amount_minor / 100, 2) }}
            · {{ $item->latest->transferred_on }}
        </p>

        @if ($item->latest->status === 'disputed')
            <p>Reject reason: {{ __(['not_received' => 'Payment not received', 'wrong_amount' => 'Incorrect amount', 'wrong_account' => 'Incorrect bank account', 'wrong_proof' => 'Incorrect payment proof', 'other' => 'Other'][$item->latest->issue_code] ?? $item->latest->issue_code) }}</p>
            <p>{{ $item->latest->review_reason }}</p>

            @if (!$item->can_pay)
                <p>
                    Do not transfer again.
                    This issue requires reconciliation.
                </p>
            @endif
        @endif
    @endif

    @if ($item->can_pay && $item->banks->isNotEmpty())
        @php
            $isProofCorrection = $item->previous_submission_id
                && $item->latest
                && $item->latest->issue_code === 'wrong_proof';
        @endphp

        <details>
            <summary>
                {{ $item->previous_submission_id
                    ? 'Resubmit payment proof'
                    : 'Submit payment proof' }}
            </summary>

            <p>
                Submit only for a transfer already completed.
                Do not repeat a transfer merely because proof was rejected.
            </p>

            @if ($isProofCorrection)
                <p>
                    Upload the correct proof for your original transfer.
                    No new transfer is required.
                    The original transfer details are preserved.
                </p>
            @endif

            <form method="POST"
                  enctype="multipart/form-data"
                  action="{{ route('academy.operations.outgoing.submit') }}">
                @csrf

                <input type="hidden" name="organization_id"
                       value="{{ $academy->id }}">

                <input type="hidden" name="obligation_id"
                       value="{{ $item->id }}">

                @if ($item->previous_submission_id)
                    <input type="hidden" name="previous_submission_id"
                           value="{{ $item->previous_submission_id }}">
                @endif

                <div class="form-actions">
                    <label>
                        Receiving account
                        @if ($isProofCorrection)
                            <input type="hidden" name="bank_id"
                                   value="{{ $item->latest->receiving_bank_account_id }}">
                            <span>Original receiving account</span>
                        @else
                            <select name="bank_id" required>
                                @foreach ($item->banks as $bank)
                                    <option value="{{ $bank->id }}">
                                        Account ending {{ $bank->account_last_four }}
                                    </option>
                                @endforeach
                            </select>
                        @endif
                    </label>

                    <label>
                        Amount ({{ $item->currency }})
                        <input name="amount" inputmode="decimal"
                               value="{{ $isProofCorrection ? number_format($item->latest->amount_minor / 100, 2, '.', '') : '' }}"
                               @if ($isProofCorrection) readonly @endif
                               required>
                    </label>

                    <label>
                        Transfer date
                        <input type="date" name="transferred_on"
                               value="{{ $isProofCorrection ? \Illuminate\Support\Carbon::parse($item->latest->transferred_on)->format('Y-m-d') : '' }}"
                               @if ($isProofCorrection) readonly @endif
                               required>
                    </label>

                    <label>
                        Transfer reference
                        <input name="transfer_reference"
                               value="{{ $isProofCorrection ? $item->latest->transfer_reference : '' }}"
                               @if ($isProofCorrection) readonly @endif
                               maxlength="120" required>
                    </label>

                    <label>
                        Payment proof
                        <input type="file" name="proof"
                               accept=".jpg,.jpeg,.png,.pdf" required>
                    </label>

                    <label>
                        Confirm your password
                        <input type="password" name="password"
                               autocomplete="current-password" required>
                    </label>

                    <label>
                        <input type="checkbox"
                               name="transfer_completed"
                               value="1" required>
                        {{ $isProofCorrection
                            ? 'This proof belongs to the original transfer.'
                            : 'I have completed this transfer.' }}
                    </label>

                    <button type="submit">{{ $isProofCorrection
                        ? 'Submit corrected proof'
                        : 'Submit proof' }}</button>
                </div>
            </form>
        </details>
    @elseif ($item->can_pay)
        <p>The recipient must configure an active receiving account.</p>
    @endif

    @if ($item->can_review)
        <details>
            <summary>Approve</summary>

            <form method="POST"
                  action="{{ route('academy.operations.outgoing.review') }}">
                @csrf

                <input type="hidden" name="organization_id"
                       value="{{ $academy->id }}">
                <input type="hidden" name="submission_id"
                       value="{{ $item->latest->id }}">
                <input type="hidden" name="operation" value="confirm">

                <div class="form-actions">
                    <label>
                        Actual received amount
                        <input name="actual_amount" value="{{ number_format($item->latest->amount_minor / 100, 2, '.', '') }}"
                               inputmode="decimal" required>
                    </label>

                    <label>
                        Date received
                        <input type="date" name="received_on" required>
                    </label>

                    <label>
                        Bank transaction reference
                        <input name="bank_reference"
                               maxlength="120" required>
                    </label>

                    <label>
                        <input type="checkbox"
                               name="receipt_verified"
                               value="1" required>
                        I checked my bank account and received this amount.
                    </label>

                    <button type="submit">Approve</button>
                </div>
            </form>
        </details>

        <details>
            <summary>Reject</summary>

            <form method="POST"
                  action="{{ route('academy.operations.outgoing.review') }}">
                @csrf

                <input type="hidden" name="organization_id"
                       value="{{ $academy->id }}">
                <input type="hidden" name="submission_id"
                       value="{{ $item->latest->id }}">
                <input type="hidden" name="operation" value="issue">

                <div class="form-actions">
                    <label>
                        Issue
                        <select name="issue_code" required>
                            <option value="not_received">Not received</option>
                            <option value="wrong_amount">Incorrect amount</option>
                            <option value="wrong_account">Incorrect bank account</option>
                            <option value="wrong_proof">Incorrect payment proof</option>
                            <option value="other">Other</option>
                        </select>
                    </label>

                    <label>
                        Actual amount received, if known
                        <input name="actual_amount" inputmode="decimal">
                    </label>

                    <label>
                        Remarks
                        <textarea name="remarks"
                                  maxlength="500" required></textarea>
                    </label>

                    <button type="submit">Reject</button>
                </div>
            </form>
        </details>
    @endif
</section>
@empty
<section class="panel">
    <p>No outgoing payment obligations.</p>
</section>
@endforelse

{{ $items->links() }}


@include('academy.operations.outgoing-secure-access')

@include('academy.operations.outgoing-reconciliation')

@endsection
