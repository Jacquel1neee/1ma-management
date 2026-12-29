@php
    $reconciliation = app(
        \App\Services\AcademyOutgoingReconciliationOverview::class
    )->forRecipient(request());
@endphp

@if ($reconciliation['items']->isNotEmpty())
    <section class="mt-6 space-y-4">
        <div>
            <h2 class="text-lg font-semibold">
                Receipt Reconciliation
            </h2>
            <p class="text-sm opacity-75">
                Review unresolved payment issues.
                Only verified receipts are credited.
            </p>
        </div>

        @foreach ($reconciliation['items'] as $item)
            <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700 space-y-4">
                <div>
                    <h3 class="font-semibold">
                        {{ $item->obligation_number }}
                    </h3>

                    <p class="text-sm">
                        {{ $item->description }}
                    </p>

                    <p class="text-sm">
                        Submission #{{ $item->id }}
                    </p>
                </div>

                <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <dt class="text-sm opacity-75">
                            Submitted amount
                        </dt>
                        <dd class="font-semibold">
                            {{ $item->currency }}
                            {{ number_format($item->amount_minor / 100, 2) }}
                        </dd>
                    </div>

                    <div>
                        <dt class="text-sm opacity-75">
                            Reported actual receipt
                        </dt>
                        <dd class="font-semibold">
                            @if ($item->actual_received_minor === null)
                                Unknown
                            @else
                                {{ $item->currency }}
                                {{ number_format($item->actual_received_minor / 100, 2) }}
                            @endif
                        </dd>
                    </div>

                    <div>
                        <dt class="text-sm opacity-75">
                            Reported issue
                        </dt>
                        <dd>
                            {{ str_replace('_', ' ', ucfirst($item->issue_code ?? 'other')) }}
                        </dd>
                    </div>

                    <div>
                        <dt class="text-sm opacity-75">
                            Previous remarks
                        </dt>
                        <dd class="break-words">
                            {{ $item->review_reason ?: '—' }}
                        </dd>
                    </div>
                </dl>

                <a
                    class="text-sm underline"
                    href="{{ route('academy.operations.outgoing.proof.download', [
                        'organizationId' => $item->organization_id,
                        'submissionId' => $item->id,
                    ]) }}"
                >
                    Download Original Payment Proof
                </a>


                <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <summary class="cursor-pointer font-medium">
                        Reassess Payment Issue
                    </summary>

                    <form
                        class="mt-4 space-y-3"
                        method="POST"
                        action="{{ route('academy.operations.outgoing.review') }}"
                    >
                        @csrf

                        <input type="hidden" name="organization_id"
                               value="{{ $item->organization_id }}">

                        <input type="hidden" name="submission_id"
                               value="{{ $item->id }}">

                        <input type="hidden" name="operation"
                               value="issue">

                        <label class="block text-sm">
                            Issue
                            <select name="issue_code"
                                    class="mt-1 block w-full rounded-lg border bg-transparent p-2"
                                    required>
                                @foreach ([
                                    'not_received' => 'Not received',
                                    'wrong_amount' => 'Wrong amount',
                                    'wrong_account' => 'Wrong account',
                                    'wrong_proof' => 'Wrong proof',
                                    'other' => 'Other',
                                ] as $code => $label)
                                    <option value="{{ $code }}"
                                        @selected($item->issue_code === $code)>
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                        </label>

                        <label class="block text-sm">
                            Actual received amount
                            <input
                                name="actual_amount"
                                type="number"
                                min="0"
                                max="999999.99"
                                step="0.01"
                                value="{{ $item->actual_received_minor === null
                                    ? ''
                                    : number_format($item->actual_received_minor / 100, 2, '.', '') }}"
                                class="mt-1 block w-full rounded-lg border bg-transparent p-2"
                            >
                        </label>

                        <p class="text-xs opacity-75">
                            Leave blank if unknown.
                            Zero means no funds received.
                            Previously reported positive receipts
                            cannot be reduced here.
                        </p>

                        <label class="block text-sm">
                            Updated remarks
                            <textarea name="remarks"
                                      maxlength="500"
                                      required
                                      rows="3"
                                      class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea>
                        </label>

                        <button type="submit"
                                class="rounded-lg border px-4 py-2 text-sm font-medium">
                            Save Reassessment
                        </button>
                    </form>
                </details>

                @if (
                    $item->issue_code === 'wrong_amount'
                    && $item->actual_received_minor !== null
                    && $item->actual_received_minor > 0
                    && $item->actual_received_minor <= $item->amount_minor
                )
                    <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                        <summary class="cursor-pointer font-medium">
                            Confirm Final Reconciliation
                        </summary>

                        <form
                            method="POST"
                            action="{{ route('academy.operations.outgoing.review') }}"
                            class="mt-4 space-y-3"
                        >
                            @csrf

                            <input type="hidden" name="organization_id"
                                   value="{{ $item->organization_id }}">

                            <input type="hidden" name="submission_id"
                                   value="{{ $item->id }}">

                            <input type="hidden" name="operation"
                                   value="reconcile">

                            <input type="hidden" name="actual_amount"
                                   value="{{ number_format($item->actual_received_minor / 100, 2, '.', '') }}">

                            <p class="font-semibold">
                                Amount to confirm:
                                {{ $item->currency }}
                                {{ number_format($item->actual_received_minor / 100, 2) }}
                            </p>

                            <label class="block text-sm">
                                Actual receipt date
                                <input type="date"
                                       name="received_on"
                                       min="{{ $item->transferred_on }}"
                                       required
                                       class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                            </label>

                            <label class="block text-sm">
                                Bank receipt reference
                                <input type="text"
                                       name="bank_reference"
                                       maxlength="120"
                                       required
                                       class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                            </label>

                            <label class="block text-sm">
                                Reconciliation remarks
                                <textarea name="remarks"
                                          maxlength="500"
                                          required
                                          rows="3"
                                          class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea>
                            </label>

                            <label class="flex items-start gap-2 text-sm">
                                <input type="checkbox"
                                       name="receipt_verified"
                                       value="1"
                                       required>

                                <span>
                                    I have personally verified the actual
                                    receipt in my receiving bank account.
                                </span>
                            </label>

                            <label class="flex items-start gap-2 text-sm">
                                <input type="checkbox"
                                       name="final_settlement_verified"
                                       value="1"
                                       required>

                                <span>
                                    I have verified the final settlement
                                    of this transaction and confirmed that
                                    no further amount is expected from it.
                                </span>
                            </label>

                            <button type="submit"
                                    class="rounded-lg bg-[#df2029] px-4 py-2 text-sm font-semibold text-white">
                                Confirm Reconciled Receipt
                            </button>
                        </form>
                    </details>
                @else
                    <p class="text-sm opacity-75">
                        This issue is not eligible for final receipt
                        settlement. Further verification is required.
                    </p>
                @endif
            </div>
        @endforeach

        {{ $reconciliation['items']->links() }}
    </section>
@endif
