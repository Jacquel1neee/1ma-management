@php
    $retryModel = match ($retryDirection) {
        'incoming' => \App\Models\AcademyIncomingRetryAuthorization::class,
        'outgoing' => \App\Models\AcademyOutgoingRetryAuthorization::class,
    };

    $retryTable = (new $retryModel)->getTable();

    $retryReady = \Illuminate\Support\Facades\Schema::hasTable($retryTable);

    $retryEligible = $retryReady
        && $retryItem->actual_received_minor !== null
        && (int) $retryItem->actual_received_minor === 0
        && $retryItem->issue_code === 'not_received';

    $retryGrants = collect();

    if ($retryReady) {
        $retryGrants = $retryModel::query()
            ->where('organization_id', $retryItem->organization_id)
            ->where('submission_id', $retryItem->id)
            ->where('recipient_user_id', auth()->id())
            ->where('authorized_by', auth()->id())
            ->where('payer_user_id', '!=', auth()->id())
            ->latest('id')
            ->limit(10)
            ->get();
    }


    $retryActive = collect();

    if ($retryReady) {
        $retryNow = now('UTC');

        $retryActive = $retryModel::query()
            ->where('organization_id', $retryItem->organization_id)
            ->where('submission_id', $retryItem->id)
            ->where('recipient_user_id', auth()->id())
            ->where('authorized_by', auth()->id())
            ->where('payer_user_id', '!=', auth()->id())
            ->whereNull('revoked_at_utc')
            ->whereNull('consumed_at_utc')
            ->whereNull('replacement_submission_id')
            ->where('authorized_at_utc', '<=', $retryNow)
            ->where('expires_at_utc', '>', $retryNow)
            ->get();

        $retryGrants = $retryActive
            ->concat($retryGrants)
            ->unique('id')
            ->values();
    }
@endphp

@if ($retryReady && ($retryEligible || $retryGrants->isNotEmpty()))
    <details class="mt-4 rounded-lg border p-4 space-y-3">
        <summary class="font-semibold cursor-pointer">
            Retry authorization
        </summary>

        <p class="text-sm">
            Authorize another transfer only after verifying that the
            original transfer failed or was returned to the payer.
            A missing receipt alone is not sufficient.
        </p>

        @error('retry_authorization')
            <p role="alert">{{ $message }}</p>
        @enderror

        @foreach ($retryGrants as $grant)
            <div class="rounded-lg border p-3 space-y-2">
                <p>
                    Authorization #{{ $grant->id }}
                    —
                    @if ($grant->consumed_at_utc)
                        Consumed
                    @elseif ($grant->revoked_at_utc)
                        Revoked
                    @elseif ($retryActive->contains('id', $grant->id))
                        Active
                    @else
                        Inactive or expired
                    @endif
                </p>

                <p class="text-sm">
                    Maximum:
                    {{ $grant->currency }}
                    {{ number_format($grant->maximum_minor / 100, 2) }}
                </p>

                <p class="text-sm">
                    Expires:
                    {{ $grant->expires_at_utc?->format('Y-m-d H:i') }} UTC
                </p>

                <p class="text-sm">{{ $grant->reason }}</p>

                @if ($retryActive->contains('id', $grant->id))
                    <form method="POST"
                          action="{{ route('academy.payments.retry.change') }}">
                        @csrf

                        <input type="hidden" name="direction"
                               value="{{ $retryDirection }}">
                        <input type="hidden" name="organization_id"
                               value="{{ $retryItem->organization_id }}">
                        <input type="hidden" name="submission_id"
                               value="{{ $retryItem->id }}">
                        <input type="hidden" name="operation"
                               value="revoke">
                        <input type="hidden" name="authorization_id"
                               value="{{ $grant->id }}">

                        <p class="text-sm">
                            If the payer may already have transferred
                            money, verify the transfer before revoking.
                        </p>

                        <button type="submit"
                                class="rounded-lg border px-4 py-2">
                            Revoke retry authorization
                        </button>
                    </form>
                @endif
            </div>
        @endforeach

        @if ($retryEligible && $retryActive->isEmpty())
            <form method="POST"
                  class="space-y-3"
                  action="{{ route('academy.payments.retry.change') }}">
                @csrf

                <input type="hidden" name="direction"
                       value="{{ $retryDirection }}">
                <input type="hidden" name="organization_id"
                       value="{{ $retryItem->organization_id }}">
                <input type="hidden" name="submission_id"
                       value="{{ $retryItem->id }}">
                <input type="hidden" name="operation" value="issue">

                <label class="block">
                    <span>Verified transfer outcome</span>
                    <select name="resolution" required
                            class="block w-full rounded-lg border p-2">
                        <option value="">Select outcome</option>
                        <option value="transfer_failed">
                            Transfer failed
                        </option>
                        <option value="transfer_returned">
                            Transfer returned
                        </option>
                    </select>
                </label>

                <label class="block">
                    <span>Maximum retry amount ({{ $retryItem->currency }})</span>
                    <input type="number"
                           name="maximum_amount"
                           min="0.01"
                           max="{{ number_format($retryItem->amount_minor / 100, 2, '.', '') }}"
                           step="0.01"
                           required
                           class="block w-full rounded-lg border p-2">
                </label>

                <label class="block">
                    <span>Authorization validity</span>
                    <select name="valid_hours" required
                            class="block w-full rounded-lg border p-2">
                        <option value="1">1 hour</option>
                        <option value="6">6 hours</option>
                        <option value="12">12 hours</option>
                        <option value="24" selected>24 hours</option>
                        <option value="48">48 hours</option>
                        <option value="72">72 hours</option>
                    </select>
                </label>

                <label class="block">
                    <span>Verification reason</span>
                    <textarea name="reason"
                              maxlength="500"
                              rows="3"
                              required
                              class="block w-full rounded-lg border p-2"></textarea>
                </label>

                <label class="flex items-start gap-2">
                    <input type="checkbox"
                           name="final_transfer_verified"
                           value="1"
                           required>
                    <span>
                        I verified the original transfer failed or
                        was returned, and no money from that transfer
                        remains received.
                    </span>
                </label>

                <button type="submit"
                        class="rounded-lg border px-4 py-2 font-medium">
                    Authorize payment retry
                </button>
            </form>
        @endif

        <p class="text-sm">
            Authorization does not confirm payment or reduce the
            outstanding balance.
        </p>
    </details>
@endif
