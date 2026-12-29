<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('My payments') }} · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body class="min-h-screen bg-gray-50 text-gray-900 dark:bg-gray-950 dark:text-gray-100">

    @if(\Illuminate\Support\Facades\Schema::hasTable('academy_notifications'))
        <div style="max-width:760px;margin:12px auto;padding:0 16px">
            @php
                $payerUnreadNotifications = \Illuminate\Support\Facades\DB::table('academy_notifications as n')
                    ->where('n.user_id', auth()->id())
                    ->where('n.module', 'payments')
                    ->whereIn('n.event_type', ['payment_approved', 'payment_rejected'])
                    ->where('n.event_key', 'like', 'payment:incoming:%')
                    ->whereNull('n.read_at')
                    ->whereExists(function ($query) {
                        $query->selectRaw('1')
                            ->from('organizations as o')
                            ->whereColumn('o.id', 'n.organization_id')
                            ->where('o.is_active', true);
                    })
                    ->count();
            @endphp

            <a href="{{ route('academy.payer.notifications.index') }}"
               aria-label="Notifications, {{ $payerUnreadNotifications }} unread">
                Notifications

                @if($payerUnreadNotifications > 0)
                    <span style="display:inline-block;background:#df2029;color:white;border-radius:999px;padding:2px 7px;font-size:12px">
                        {{ $payerUnreadNotifications > 99 ? '99+' : $payerUnreadNotifications }}
                    </span>
                @endif
            </a>
        </div>
    @endif


<header class="border-b border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
    <div class="mx-auto flex max-w-4xl items-center justify-between gap-4 px-4 py-4">
        <span class="font-semibold">{{ config('app.name') }}</span>

        @if(Route::has('logout'))
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="text-sm font-medium">
                    {{ __('Log out') }}
                </button>
            </form>
        @endif
    </div>
</header>

<main class="mx-auto max-w-4xl space-y-6 px-4 py-6">
    <div>
        <h1 class="text-2xl font-semibold">{{ __('My payments') }}</h1>

        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {{ __('View authorized invoices and submit manual bank transfer receipts.') }}
        </p>
    </div>

    @if(session('payer_payment_saved'))
        <div role="status"
             class="rounded-xl border border-green-300 p-4 text-sm text-green-700 dark:text-green-300">
            {{ session('payer_payment_saved') }}
        </div>
    @endif

    @if($errors->any())
        <div role="alert"
             class="rounded-xl border border-red-300 p-4 text-sm text-red-700 dark:text-red-300">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <section class="space-y-4">
        <h2 class="font-semibold">{{ __('Authorized invoices') }}</h2>

        @forelse($grants as $grant)
            <article class="space-y-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900 sm:p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold">{{ $grant->academy_name }}</h3>

                        <p class="text-sm text-gray-500">
                            {{ $grant->invoice_number }}
                        </p>
                    </div>

                    <div class="text-right">
                        <p class="text-xs text-gray-500">{{ __('Outstanding') }}</p>

                        <p class="text-xl font-semibold">
                            {{ $grant->currency }}
                            {{ number_format($grant->outstanding_minor / 100, 2) }}
                        </p>
                    </div>
                </div>

                <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-gray-500">{{ __('Due date') }}</dt>
                        <dd>{{ $grant->due_on }}</dd>
                    </div>

                    <div>
                        <dt class="text-gray-500">{{ __('Invoice total') }}</dt>
                        <dd>
                            {{ $grant->currency }}
                            {{ number_format($grant->total_minor / 100, 2) }}
                        </dd>
                    </div>

                    <div>
                        <dt class="text-gray-500">{{ __('Receiving bank') }}</dt>
                        <dd>
                            {{ $grant->bank_name }}
                            •••• {{ $grant->account_last_four }}
                        </dd>
                    </div>

                    <div>
                        <dt class="text-gray-500">{{ __('Authorization expires') }}</dt>
                        <dd>
                            {{ \Carbon\CarbonImmutable::parse(
                                $grant->expires_at_utc,
                                'UTC'
                            )->setTimezone($grant->timezone)->format('Y-m-d H:i') }}
                        </dd>
                    </div>
                </dl>

                @if(!$grant->pending && $grant->outstanding_minor > 0 && $grant->resubmissions->isEmpty())
                    <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                        <summary class="cursor-pointer text-sm font-medium">
                            {{ __('View bank transfer details') }}
                        </summary>

                        <form method="POST"
                              action="{{ route('academy.payer.bank-details') }}"
                              class="mt-3 space-y-3">
                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $grant->organization_id }}">

                            <input type="hidden"
                                   name="authorization_id"
                                   value="{{ $grant->id }}">

                            <label class="block text-sm">
                                {{ __('Confirm your password') }}

                                <input type="password"
                                       name="password"
                                       autocomplete="current-password"
                                       required
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-950">
                            </label>

                            <p class="text-xs text-gray-500">
                                {{ __('Access to bank details is recorded for security.') }}
                            </p>

                            <button type="submit"
                                    class="rounded-lg border px-4 py-2 text-sm font-medium">
                                {{ __('Show bank details') }}
                            </button>
                        </form>
                    </details>
                @endif

                @if($grant->pending)
                    <div class="rounded-lg border border-amber-300 p-3 text-sm">
                        {{ __('A payment is awaiting recipient verification.') }}
                    </div>
                @elseif($grant->outstanding_minor > 0)
                    @php
                        $previousPayment = $grant->resubmissions->first();
                    @endphp
                    <details class="border-t border-gray-200 pt-4 dark:border-gray-700">
                        <summary class="cursor-pointer font-medium">
                            {{ __('Submit payment proof') }}
                        </summary>

                        @if($previousPayment)
                            <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">
                                {{ __('Submit corrected proof for an existing transfer. Do not transfer again simply because proof was rejected.') }}
                            </p>
                        @endif

                        <form method="POST"
                              data-payment-correction
                              enctype="multipart/form-data"
                              action="{{ route('academy.payer.submit') }}"
                              class="mt-4 space-y-4">
                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $grant->organization_id }}">

                            <input type="hidden"
                                   name="authorization_id"
                                   value="{{ $grant->id }}">

                            @if($grant->resubmissions->isNotEmpty())
                                <label class="block text-sm">
                                    {{ __('Payment submission type') }}

                                    <select name="previous_submission_id" required
                                            class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-950">
                                        <option value="" disabled selected>
                                            {{ __('Select rejected payment') }}
                                        </option>

                                        @foreach($grant->resubmissions as $previous)
                                            <option value="{{ $previous->id }}"
                                                    data-reference="{{ $previous->transfer_reference }}"
                                                    data-amount="{{ isset($previous->amount_minor) ? number_format($previous->amount_minor / 100, 2, '.', '') : '' }}"
                                                    data-date="{{ isset($previous->transferred_on) ? substr((string) $previous->transferred_on, 0, 10) : '' }}"
                                                    data-issue="{{ $previous->issue_code ?? '' }}">
                                                {{ __('Resubmit') }}
                                                #{{ $previous->id }}
                                                · {{ $previous->transfer_reference }}
                                            </option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif

                            <label class="block text-sm">
                                {{ __('Amount transferred') }}
                                ({{ $grant->currency }})

                                <input type="number"
                                       name="amount"
                                       min="0.01"
                                       max="{{ number_format(min(99999999, $grant->outstanding_minor) / 100, 2, '.', '') }}"
                                       step="0.01"
                                       inputmode="decimal"
                                       required
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-950">
                            </label>

                            <label class="block text-sm">
                                {{ __('Transfer date') }}

                                <input type="date"
                                       name="transferred_on"
                                       max="{{ now($grant->timezone)->toDateString() }}"
                                       value="{{ now($grant->timezone)->toDateString() }}"
                                       required
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-950">
                            </label>

                            <label class="block text-sm">
                                {{ __('Bank transfer reference') }}

                                <input type="text"
                                       name="transfer_reference"
                                       maxlength="120"
                                       required
                                       class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-950">
                            </label>

                            <label class="block text-sm">
                                {{ __('Transfer screenshot or receipt') }}

                                <input type="file"
                                       name="proof"
                                       accept="image/jpeg,image/png,application/pdf"
                                       required
                                       class="mt-2 block w-full text-sm">

                                <span class="mt-1 block text-xs text-gray-500">
                                    JPG, PNG, PDF · Max 10 MB
                                </span>
                            </label>

                            <label class="flex items-start gap-2 text-sm">
                                <input type="checkbox"
                                       name="transfer_completed"
                                       value="1"
                                       required
                                       class="mt-1">

                                <span>
                                    {{ __('I confirm that this transfer has been made and the submitted information is accurate.') }}
                                </span>
                            </label>

                            <button type="submit"
                                    class="w-full rounded-lg bg-red-600 px-4 py-3 text-sm font-semibold text-white hover:bg-red-700">
                                {{ __('Submit payment proof') }}
                            </button>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <div class="rounded-xl border border-gray-200 p-8 text-center text-sm text-gray-500 dark:border-gray-700">
                {{ __('No active payment authorizations.') }}
            </div>
        @endforelse

        {{ $grants->links() }}
    </section>

    <section class="space-y-4">
        <h2 class="font-semibold">{{ __('Payment history') }}</h2>

        @forelse($history as $payment)
            <article class="space-y-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                <div class="flex flex-wrap justify-between gap-3">
                    <div>
                        <p class="font-semibold">{{ $payment->academy_name }}</p>

                        <p class="text-sm text-gray-500">
                            {{ $payment->invoice_number }}
                        </p>
                    </div>

                    <div class="text-right">
                        <p class="font-semibold">
                            {{ $payment->currency }}
                            {{ number_format($payment->amount_minor / 100, 2) }}
                        </p>

                        <p class="text-sm capitalize">
                            {{ __(['pending' => 'Pending', 'confirmed' => 'Approved', 'disputed' => 'Rejected'][$payment->status] ?? $payment->status) }}
                        </p>
                    </div>
                </div>

                <p class="break-all text-sm">
                    {{ __('Transfer reference') }}:
                    {{ $payment->transfer_reference }}
                </p>

                <p class="text-sm">
                    {{ __('Transfer date') }}:
                    {{ $payment->transferred_on }}
                </p>

                @if($payment->previous_submission_id)
                    <p class="text-sm text-gray-500">
                        {{ __('Resubmission of payment') }}
                        #{{ $payment->previous_submission_id }}
                    </p>
                @endif

                @if($payment->actual_received_minor !== null)
                    <p class="text-sm">
                        {{ __('Actual amount received') }}:
                        {{ $payment->currency }}
                        {{ number_format($payment->actual_received_minor / 100, 2) }}
                    </p>
                @endif

                @if($payment->issue_code)
                    <p class="text-sm text-red-600">
                        {{ __(['not_received' => 'Payment not received', 'wrong_amount' => 'Incorrect amount', 'wrong_account' => 'Incorrect bank account', 'wrong_proof' => 'Incorrect payment proof', 'other' => 'Other'][$payment->issue_code] ?? $payment->issue_code) }}
                    </p>
                @endif


                @if($payment->status === 'disputed')
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                        {{ __('Check the rejection reason before taking further action. Do not transfer again simply because your payment proof was rejected.') }}
                    </p>
                @endif

                @if($payment->review_reason)
                    <p class="break-words text-sm">
                        {{ $payment->review_reason }}
                    </p>
                @endif

                <a href="{{ route('academy.payments.proof.download', [
                    'organizationId' => $payment->organization_id,
                    'submissionId' => $payment->id,
                ]) }}"
                   class="inline-flex rounded-lg border px-4 py-2 text-sm">
                    {{ __('Download payment proof') }}
                </a>
            </article>
        @empty
            <div class="rounded-xl border border-gray-200 p-8 text-center text-sm text-gray-500 dark:border-gray-700">
                {{ __('No payment history.') }}
            </div>
        @endforelse

        {{ $history->links() }}
    </section>

    <p class="text-center text-xs text-gray-500">
        {{ __('A submitted receipt does not mean the payment has been confirmed.') }}
    </p>
</main>
<script>
document.querySelectorAll('form[data-payment-correction]').forEach(function (form) {
    const previous = form.querySelector('[name="previous_submission_id"]');

    if (!previous) {
        return;
    }

    const amount = form.querySelector('[name="amount"]');
    const date = form.querySelector('[name="transferred_on"]');
    const reference = form.querySelector('[name="transfer_reference"]');

    const update = function () {
        const option = previous.options[previous.selectedIndex];

        if (!option || !option.value) {
            return;
        }

        const correction = option.dataset.issue === 'wrong_proof';

        if (option.dataset.amount) {
            amount.value = option.dataset.amount;
        }

        if (option.dataset.date) {
            date.value = option.dataset.date;
        }

        reference.value = option.dataset.reference || '';

        amount.readOnly = correction && Boolean(option.dataset.amount);
        date.readOnly = correction && Boolean(option.dataset.date);
        reference.readOnly = correction;
    };

    previous.addEventListener('change', update);

    if (previous.options.length === 2) {
        previous.selectedIndex = 1;
        update();
    }
});
</script>
</body>
</html>
