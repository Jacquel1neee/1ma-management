@extends('layouts.management')

@section('content')
<div class="academy-workspace space-y-6">
    <div>
        <h1 class="text-2xl font-semibold">
            {{ ($settlementOnly ?? false)
                ? __('Payment Settlement')
                : __('Payments') }}
        </h1>

        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {{ __('Review manual bank transfers and verify actual receipts.') }}
        </p>
    </div>


    @if($settlementOnly ?? false)
        <div data-settlement-only="true"
             class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
            <p class="font-semibold">
                {{ __('Historical payment settlement') }}
            </p>
            <p class="mt-1">
                {{ __('Finance is disabled. Existing payment receipts may still be reviewed and settled by their authorized recipient.') }}
            </p>
        </div>
    @else
    <div>
        <a href="{{ route('academy.payments.authorizations.index') }}"
           class="inline-flex rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium dark:border-gray-600">
            {{ __('Manage payment authorizations') }}
        </a>
    </div>


    @if(\Illuminate\Support\Facades\Schema::hasTable('academy_outgoing_obligations')
        && \Illuminate\Support\Facades\Schema::hasTable('academy_outgoing_submissions')
        && \Illuminate\Support\Facades\Route::has('academy.operations.outgoing.index'))
        <nav class="flex flex-wrap gap-2" aria-label="Payment workspace">
            <a href="{{ route('academy.payments.index') }}"
               aria-current="page"
               class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white">
                {{ __('Incoming Payments') }}
            </a>

            <a href="{{ route('academy.operations.outgoing.index') }}"
               class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium dark:border-gray-600">
                {{ __('Outgoing Payments') }}
            </a>

            <a href="{{ route('academy.operations.payroll') }}"
               class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium dark:border-gray-600">
                {{ __('Payroll') }}
            </a>
        </nav>
    @endif

    @endif

    @if(session('payment_saved'))
        <div role="status"
             class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950 dark:text-green-200">
            {{ session('payment_saved') }}
        </div>
    @endif

    @if($errors->any())
        <div role="alert"
             class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-950 dark:text-red-200">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        @foreach([
            'pending' => __('Pending review'),
            'confirmed' => __('Approved'),
            'disputed' => __('Rejected'),
        ] as $key => $label)
            <a href="{{ route('academy.payments.index', ['status' => $key]) }}"
               @if($status === $key) aria-current="page" @endif
               class="rounded-xl border p-4 transition
               {{ $status === $key
                   ? 'border-red-500'
                   : 'border-gray-200 dark:border-gray-700' }}">
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ $label }}
                </p>

                <p class="mt-2 text-2xl font-semibold">
                    {{ number_format($counts[$key] ?? 0) }}
                </p>
            </a>
        @endforeach
    </div>

    <div class="rounded-xl border border-gray-200 p-4 text-sm dark:border-gray-700">
        {{ __('Only confirm a payment after checking that the money has actually arrived in the receiving bank account. A transfer screenshot alone is not confirmation.') }}
    </div>

    @forelse($submissions as $submission)
        <article class="space-y-4 rounded-xl border border-gray-200 p-4 dark:border-gray-700 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold">
                        {{ $submission->student_name }}
                    </h2>

                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ $submission->student_code }}
                        · {{ $submission->invoice_number }}
                    </p>
                </div>

                <div class="text-right">
                    <p class="text-xl font-semibold">
                        {{ $submission->currency }}
                        {{ number_format($submission->amount_minor / 100, 2) }}
                    </p>

                    <p class="text-sm capitalize">
                        {{ __(['pending' => 'Pending', 'confirmed' => 'Approved', 'disputed' => 'Rejected'][$submission->status] ?? $submission->status) }}
                    </p>
                </div>
            </div>

            <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">
                        {{ __('Transfer date') }}
                    </dt>
                    <dd>{{ $submission->transferred_on }}</dd>
                </div>

                <div>
                    <dt class="text-gray-500 dark:text-gray-400">
                        {{ __('Transfer reference') }}
                    </dt>
                    <dd class="break-all">
                        {{ $submission->transfer_reference }}
                    </dd>
                </div>

                <div>
                    <dt class="text-gray-500 dark:text-gray-400">
                        {{ __('Invoice total') }}
                    </dt>
                    <dd>
                        {{ $submission->currency }}
                        {{ number_format($submission->invoice_total_minor / 100, 2) }}
                    </dd>
                </div>

                <div>
                    <dt class="text-gray-500 dark:text-gray-400">
                        {{ __('Invoice status') }}
                    </dt>
                    <dd class="capitalize">
                        {{ __($submission->invoice_status) }}
                    </dd>
                </div>
            </dl>

            @if($submission->previous_submission_id)
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Resubmission of payment') }}
                    #{{ $submission->previous_submission_id }}
                </p>
            @endif

            <a href="{{ route('academy.payments.proof.download', [
                'organizationId' => $organization->id,
                'submissionId' => $submission->id,
            ]) }}"
               class="inline-flex rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium dark:border-gray-600">
                {{ __('Download payment proof') }}
            </a>

            @if($submission->status === 'pending')
                <div class="grid grid-cols-1 gap-4 border-t border-gray-200 pt-4 dark:border-gray-700 lg:grid-cols-2">
                    <details class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                        <summary class="cursor-pointer font-medium">
                            {{ __('Approve') }}
                        </summary>

                        <form method="POST"
                              action="{{ route('academy.payments.review') }}"
                              class="mt-4 space-y-3">
                            @csrf

                            <input type="hidden" name="organization_id"
                                   value="{{ $organization->id }}">

                            <input type="hidden" name="submission_id"
                                   value="{{ $submission->id }}">

                            <input type="hidden" name="operation"
                                   value="confirm">

                            <label class="block text-sm">
                                {{ __('Actual amount received') }}
                                ({{ $submission->currency }})

                                <input type="number"
                                       min="0.01"
                                       max="999999.99"
                                       step="0.01"
                                       inputmode="decimal"
                                       name="actual_amount"
                                       value="{{ number_format($submission->amount_minor / 100, 2, '.', '') }}"
                                       required
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                            </label>

                            <label class="block text-sm">
                                {{ __('Date received') }}

                                <input type="date"
                                       name="received_on"
                                       min="{{ $submission->transferred_on }}"
                                       max="{{ $today }}"
                                       value="{{ $today }}"
                                       required
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                            </label>

                            <label class="block text-sm">
                                {{ __('Actual bank reference') }}

                                <input type="text"
                                       name="bank_reference"
                                       value="{{ $submission->transfer_reference }}"
                                       maxlength="120"
                                       required
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                            </label>

                            <label class="block text-sm">
                                {{ __('Remarks') }}

                                <textarea name="remarks"
                                          maxlength="500"
                                          rows="2"
                                          class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900"></textarea>
                            </label>

                            <label class="flex items-start gap-2 text-sm">
                                <input type="checkbox"
                                       name="receipt_verified"
                                       value="1"
                                       required
                                       class="mt-1">

                                <span>
                                    {{ __('I have checked the actual bank receipt.') }}
                                </span>
                            </label>

                            <button type="submit"
                                    class="w-full rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">
                                {{ __('Approve') }}
                            </button>
                        </form>
                    </details>

                    <details class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                        <summary class="cursor-pointer font-medium">
                            {{ __('Reject') }}
                        </summary>

                        <form method="POST"
                              action="{{ route('academy.payments.review') }}"
                              class="mt-4 space-y-3">
                            @csrf

                            <input type="hidden" name="organization_id"
                                   value="{{ $organization->id }}">

                            <input type="hidden" name="submission_id"
                                   value="{{ $submission->id }}">

                            <input type="hidden" name="operation"
                                   value="issue">

                            <label class="block text-sm">
                                {{ __('Reject reason') }}

                                <select name="issue_code"
                                        required
                                        class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                                    <option value="">
                                        {{ __('Select a reason') }}
                                    </option>

                                    @foreach([
                                        'not_received' => __('Payment not received'),
                                        'wrong_amount' => __('Incorrect amount'),
                                        'wrong_account' => __('Incorrect bank account'),
                                        'wrong_proof' => __('Incorrect payment proof'),
                                        'other' => __('Other'),
                                    ] as $key => $label)
                                        <option value="{{ $key }}">
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>

                            <label class="block text-sm">
                                {{ __('Actual amount received, if known') }}

                                <input type="number"
                                       name="actual_amount"
                                       min="0"
                                       max="999999.99"
                                       step="0.01"
                                       inputmode="decimal"
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                            </label>

                            <label class="block text-sm">
                                {{ __('Explain the rejection') }}

                                <textarea name="remarks"
                                          required
                                          maxlength="500"
                                          rows="3"
                                          class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900"></textarea>
                            </label>

                            <button type="submit"
                                    class="w-full rounded-lg border border-red-600 px-4 py-2 text-sm font-semibold text-red-600">
                                {{ __('Reject') }}
                            </button>
                        </form>
                    </details>
                </div>
            @else
                <div class="space-y-2 border-t border-gray-200 pt-4 text-sm dark:border-gray-700">
                    @if($submission->actual_received_minor !== null)
                        <p>
                            {{ __('Actual amount received') }}:
                            {{ $submission->currency }}
                            {{ number_format($submission->actual_received_minor / 100, 2) }}
                        </p>
                    @endif

                    @if($submission->issue_code)
                        <p>
                            {{ __('Issue') }}:
                            {{ __(str_replace('_', ' ', $submission->issue_code)) }}
                        </p>
                    @endif

                    @if($submission->review_reason)
                        <p class="break-words">
                            {{ $submission->review_reason }}
                        </p>
                    @endif
                </div>
            @endif
        </article>
    @empty
        <div class="rounded-xl border border-gray-200 p-10 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
            {{ __('No payment submissions found.') }}
        </div>
    @endforelse

    {{ $submissions->links() }}
</div>

@include('academy.incoming-reconciliation')

@endsection
