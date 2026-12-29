
@php
    $incomingReconciliation = app(
        \App\Services\AcademyIncomingReconciliationOverview::class
    )->forRecipient(request());
@endphp

<section class="panel" id="incoming-reconciliation">
    <h2>Incoming payment reconciliation</h2>

    <p>
        Review disputed payments against actual bank receipts.
        Only confirmed amounts reduce the outstanding invoice balance.
    </p>

    @if ($errors->has('reconciliation'))
        <p role="alert">
            {{ $errors->first('reconciliation') }}
        </p>
    @endif

    @forelse ($incomingReconciliation['items'] as $receipt)
        <div class="panel"
             id="incoming-reconciliation-{{ $receipt->id }}">

            <h3>{{ $receipt->invoice_number }}</h3>

            <p>
                Submitted:
                {{ $receipt->currency }}
                {{ number_format($receipt->amount_minor / 100, 2) }}
            </p>

            <p>
                Actual receipt:
                @if ($receipt->actual_received_minor === null)
                    Not verified
                @else
                    {{ $receipt->currency }}
                    {{ number_format($receipt->actual_received_minor / 100, 2) }}
                @endif
            </p>

            <p>
                Issue:
                {{ str_replace('_', ' ', $receipt->issue_code ?? 'unknown') }}
            </p>

            @if ($receipt->review_reason)
                <p>{{ $receipt->review_reason }}</p>
            @endif

            <p>
                <a href="{{ route('academy.payments.proof.download', [
                    $receipt->organization_id,
                    $receipt->id,
                ]) }}">
                    Download original payment proof
                </a>
            </p>



            <details>
                <summary>Reassess payment issue</summary>

                <form method="POST"
                      action="{{ route('academy.payments.review') }}">

                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $incomingReconciliation['organization_id'] }}">

                    <input type="hidden"
                           name="submission_id"
                           value="{{ $receipt->id }}">

                    <input type="hidden"
                           name="operation"
                           value="issue">

                    <div class="form-actions">
                        <label>
                            Actual amount received
                            <input type="number"
                                   name="actual_amount"
                                   min="0"
                                   max="999999.99"
                                   step="0.01"
                                   value="{{ $receipt->actual_received_minor === null
                                       ? ''
                                       : number_format(
                                           $receipt->actual_received_minor / 100,
                                           2,
                                           '.',
                                           ''
                                       ) }}">
                        </label>

                        <label>
                            Payment issue
                            <select name="issue_code" required>
                                @foreach ([
                                    'not_received' => 'Not received',
                                    'wrong_amount' => 'Wrong amount',
                                    'wrong_account' => 'Wrong account',
                                    'wrong_proof' => 'Wrong proof',
                                    'other' => 'Other',
                                ] as $code => $label)
                                    <option value="{{ $code }}"
                                        @selected($receipt->issue_code === $code)>
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                        </label>

                        <label>
                            Updated verification remarks
                            <textarea name="remarks"
                                      maxlength="500"
                                      required></textarea>
                        </label>
                    </div>

                    <p>
                        Leave the amount blank if it remains unknown.
                        Reassessment does not confirm payment or authorize
                        another bank transfer.
                    </p>

                    <button type="submit">
                        Save reassessment
                    </button>
                </form>
            </details>

            @if (
                $receipt->issue_code === 'wrong_amount'
                && $receipt->actual_received_minor !== null
                && $receipt->actual_received_minor > 0
                && $receipt->actual_received_minor <= $receipt->amount_minor
            )
                <form method="POST"
                      action="{{ route('academy.payments.review') }}">

                    @csrf

                    <input type="hidden"
                           name="organization_id"
                           value="{{ $incomingReconciliation['organization_id'] }}">

                    <input type="hidden"
                           name="submission_id"
                           value="{{ $receipt->id }}">

                    <input type="hidden"
                           name="operation"
                           value="reconcile">

                    <input type="hidden"
                           name="actual_amount"
                           value="{{ number_format(
                               $receipt->actual_received_minor / 100,
                               2,
                               '.',
                               ''
                           ) }}">

                    <div class="form-actions">
                        <label>
                            Actual receipt date
                            <input type="date"
                                   name="received_on"
                                   min="{{ $receipt->transferred_on }}"
                                   required>
                        </label>

                        <label>
                            Bank receipt reference
                            <input name="bank_reference"
                                   maxlength="120"
                                   required>
                        </label>

                        <label>
                            Reconciliation remarks
                            <textarea name="remarks"
                                      maxlength="500"
                                      required></textarea>
                        </label>
                    </div>

                    <p>
                        <label>
                            <input type="checkbox"
                                   name="receipt_verified"
                                   value="1"
                                   required>
                            I personally verified the actual bank receipt.
                        </label>
                    </p>

                    <p>
                        <label>
                            <input type="checkbox"
                                   name="final_settlement_verified"
                                   value="1"
                                   required>
                            I verified the final settlement amount.
                        </label>
                    </p>

                    <button type="submit">
                        Confirm reconciled receipt
                    </button>
                </form>
            @else
                <p>
                    Further verification is required before settlement.
                    Do not request another transfer until the original
                    payment has been resolved.
                </p>
            @endif
        </div>
    @empty
        <p>No unresolved disputed payments assigned to you.</p>
    @endforelse

    {{ $incomingReconciliation['items']->links() }}
</section>
