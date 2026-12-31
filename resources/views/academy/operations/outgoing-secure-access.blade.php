@php
    $secureAccess = app(
        \App\Services\AcademyOutgoingWorkspaceAccess::class
    )->overview(request());
@endphp

<div class="space-y-6 mt-6">

    @if($secureAccess['is_owner'] && ! $settlementOnly)
        <section class="rounded-xl border border-neutral-200 dark:border-neutral-800 p-4 space-y-4">
            <h2 class="text-lg font-semibold">
                Receiving Bank Details
            </h2>

            <p class="text-sm opacity-75">
                Verify your password to view the receiving account
                for a specific payment obligation.
                Viewing bank details does not record a payment.
            </p>

            @forelse($secureAccess['payable'] as $payment)
                <div class="rounded-lg border border-neutral-200 dark:border-neutral-800 p-4 space-y-3">

                    <div class="font-semibold">
                        {{ $payment['number'] }}
                    </div>

                    <div class="text-sm">
                        {{ $payment['description'] }}
                    </div>

                    <div class="text-sm">
                        Outstanding:
                        {{ $payment['currency'] }}
                        {{ number_format($payment['outstanding_minor'] / 100, 2) }}
                    </div>

                    @if($payment['blocked'])
                        <p class="text-sm text-amber-600">
                            Reconciliation required before another transfer.
                        </p>
                    @elseif($payment['banks']->isEmpty())
                        <p class="text-sm opacity-75">
                            No eligible receiving account available.
                        </p>
                    @else
                        <form method="POST"
                              action="{{ route('academy.operations.outgoing.bank.reveal') }}"
                              class="grid gap-3 sm:grid-cols-2">
                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $secureAccess['organization_id'] }}">

                            <input type="hidden"
                                   name="obligation_id"
                                   value="{{ $payment['id'] }}">

                            <label class="block text-sm">
                                Receiving account

                                <select name="bank_id"
                                        required
                                        class="block w-full rounded-lg border p-2 mt-1 bg-transparent">
                                    @foreach($payment['banks'] as $bank)
                                        <option value="{{ $bank->id }}">
                                            Account ending {{ $bank->account_last_four }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>

                            <label class="block text-sm">
                                Confirm your password

                                <input type="password"
                                       name="password"
                                       autocomplete="current-password"
                                       required
                                       maxlength="255"
                                       class="block w-full rounded-lg border p-2 mt-1 bg-transparent">
                            </label>

                            <div class="sm:col-span-2">
                                <button type="submit"
                                        class="rounded-lg bg-red-600 text-white px-4 py-2 text-sm font-medium">
                                    View Receiving Bank Details
                                </button>
                            </div>
                        </form>
                    @endif
                </div>
            @empty
                <p class="text-sm opacity-75">
                    No payment obligations currently available for transfer.
                </p>
            @endforelse

            {{ $secureAccess['payable']->appends(request()->only('page', 'proof_history_page'))->links() }}
        </section>
    @endif

    <section class="rounded-xl border border-neutral-200 dark:border-neutral-800 p-4 space-y-4">

        <h2 class="text-lg font-semibold">
            Private Payment Proof History
        </h2>

        <p class="text-sm opacity-75">
            Only proofs submitted by you or addressed to you
            are available for download.
            Previous submissions remain available after resubmission.
        </p>

        @forelse($secureAccess['history'] as $submission)
            <article class="rounded-lg border border-neutral-200 dark:border-neutral-800 p-4 space-y-2">

                <div class="flex flex-wrap justify-between gap-2">
                    <span class="font-semibold">
                        Submission #{{ $submission->id }}
                    </span>

                    <span class="text-sm">
                        {{ __(['pending' => 'Pending', 'confirmed' => 'Approved', 'disputed' => 'Rejected'][$submission->status] ?? $submission->status) }}
                    </span>
                </div>

                <div class="text-sm">
                    Obligation #{{ $submission->obligation_id }}
                    · {{ $submission->currency }}
                    {{ number_format($submission->amount_minor / 100, 2) }}
                </div>

                <div class="text-sm opacity-75">
                    Transfer date:
                    {{ \Illuminate\Support\Carbon::parse($submission->transferred_on)->format('Y-m-d') }}
                </div>

                @if($submission->previous_submission_id)
                    <div class="text-sm">
                        Resubmission of #{{ $submission->previous_submission_id }}
                    </div>
                @endif

                @if($submission->actual_received_minor !== null)
                    <div class="text-sm">
                        Actual received:
                        {{ $submission->currency }}
                        {{ number_format($submission->actual_received_minor / 100, 2) }}
                    </div>
                @endif

                @if($submission->issue_code)
                    <div class="text-sm text-amber-600">
                        Issue:
                        {{ ucfirst(str_replace('_', ' ', $submission->issue_code)) }}
                    </div>
                @endif

                @if($submission->review_reason)
                    <p class="text-sm break-words">
                        {{ $submission->review_reason }}
                    </p>
                @endif

                <a class="inline-block rounded-lg border px-3 py-2 text-sm font-medium"
                   href="{{ route('academy.operations.outgoing.proof.download', [
                       'organizationId' => $secureAccess['organization_id'],
                       'submissionId' => $submission->id,
                   ]) }}">
                    Download Payment Proof
                </a>
            </article>
        @empty
            <p class="text-sm opacity-75">
                No private payment proofs available.
            </p>
        @endforelse

        {{ $secureAccess['history']->appends(request()->only('page', 'bank_access_page'))->links() }}

    </section>
</div>
