@extends('layouts.management')

@section('content')
<div class="academy-workspace space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">
                {{ __('Payment authorizations') }}
            </h1>

            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Authorize a verified payer for a specific invoice.') }}
            </p>
        </div>

        <a href="{{ route('academy.payments.index') }}"
           class="rounded-lg border px-4 py-2 text-sm">
            {{ __('Back to payments') }}
        </a>
    </div>

    @if(session('authorization_saved'))
        <div role="status"
             class="rounded-lg border border-green-300 p-4 text-sm text-green-700 dark:text-green-300">
            {{ session('authorization_saved') }}
        </div>
    @endif

    @if($errors->any())
        <div role="alert"
             class="rounded-lg border border-red-300 p-4 text-sm text-red-700 dark:text-red-300">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <section class="space-y-4 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
        <h2 class="font-semibold">
            {{ __('Create payment authorization') }}
        </h2>

        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('Verify the payer identity before granting access. Authorization allows the selected account to submit payment proof for this invoice only.') }}
        </p>

        @if($banks->isEmpty())
            <p class="text-sm">
                {{ __('Configure an active academy receiving bank account in Settings first.') }}
            </p>
        @else
            <form method="POST"
                  action="{{ route('academy.payments.authorizations.change') }}"
                  class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                @csrf

                <input type="hidden"
                       name="organization_id"
                       value="{{ $organization->id }}">

                <input type="hidden"
                       name="operation"
                       value="grant">

                <label class="block text-sm sm:col-span-2">
                    {{ __('Outstanding invoice') }}

                    <select name="invoice_id"
                            required
                            class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                        <option value="">
                            {{ __('Select invoice') }}
                        </option>

                        @foreach($invoices as $invoice)
                            <option value="{{ $invoice->id }}">
                                {{ $invoice->invoice_number }}
                                · {{ $invoice->student_name }}
                                · {{ $invoice->student_code }}
                                · {{ $invoice->currency }}
                                {{ number_format($invoice->total_minor / 100, 2) }}
                                ({{ __('Invoice total') }})
                            </option>
                        @endforeach
                    </select>
                </label>

                <label class="block text-sm">
                    {{ __('Verified payer account ID') }}

                    <input type="number"
                           name="payer_id"
                           min="1"
                           required
                           inputmode="numeric"
                           class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                </label>

                <label class="block text-sm">
                    {{ __('Receiving bank account') }}

                    <select name="bank_id"
                            required
                            class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                        @foreach($banks as $bank)
                            <option value="{{ $bank->id }}">
                                {{ $bank->bank_name }}
                                •••• {{ $bank->account_last_four }}
                            </option>
                        @endforeach
                    </select>
                </label>

                <label class="block text-sm">
                    {{ __('Authorization validity (days)') }}

                    <input type="number"
                           name="valid_days"
                           min="1"
                           max="90"
                           value="30"
                           required
                           class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                </label>

                <label class="block text-sm">
                    {{ __('Confirm your password') }}

                    <input type="password"
                           name="password"
                           autocomplete="current-password"
                           required
                           class="mt-1 w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">
                </label>

                <div class="sm:col-span-2">
                    <button type="submit"
                            @disabled($invoices->isEmpty())
                            class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">
                        {{ __('Create authorization') }}
                    </button>
                </div>
            </form>

            {{ $invoices->links() }}
        @endif
    </section>

    <section class="space-y-4">
        <h2 class="font-semibold">
            {{ __('Authorization history') }}
        </h2>

        @forelse($grants as $grant)
            @php
                $expired = \Carbon\CarbonImmutable::parse(
                    $grant->expires_at_utc,
                    'UTC'
                )->lessThanOrEqualTo($nowUtc);
            @endphp

            <article class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="font-semibold">
                            {{ $grant->invoice_number }}
                        </p>

                        <p class="text-sm text-gray-500">
                            {{ __('Authorization') }} #{{ $grant->id }}
                        </p>
                    </div>

                    <span class="rounded-full border px-3 py-1 text-xs">
                        @if(!$grant->is_active)
                            {{ __('Revoked') }}
                        @elseif($expired)
                            {{ __('Expired') }}
                        @elseif($grant->invoice_status === 'paid')
                            {{ __('Invoice paid') }}
                        @else
                            {{ __('Active') }}
                        @endif
                    </span>
                </div>

                <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-gray-500">
                            {{ __('Payer account ID') }}
                        </dt>
                        <dd>#{{ $grant->payer_user_id }}</dd>
                    </div>

                    <div>
                        <dt class="text-gray-500">
                            {{ __('Designated recipient ID') }}
                        </dt>
                        <dd>#{{ $grant->recipient_user_id }}</dd>
                    </div>

                    <div>
                        <dt class="text-gray-500">
                            {{ __('Expires at') }}
                        </dt>

                        <dd>
                            {{ \Carbon\CarbonImmutable::parse(
                                $grant->expires_at_utc,
                                'UTC'
                            )->setTimezone(
                                $organization->timezone
                            )->format('Y-m-d H:i') }}
                        </dd>
                    </div>
                </dl>

                @if($grant->is_active)
                    <details class="border-t pt-3 dark:border-gray-700">
                        <summary class="cursor-pointer text-sm font-medium text-red-600">
                            {{ __('Revoke authorization') }}
                        </summary>

                        <form method="POST"
                              action="{{ route('academy.payments.authorizations.change') }}"
                              class="mt-3 space-y-3">
                            @csrf

                            <input type="hidden"
                                   name="organization_id"
                                   value="{{ $organization->id }}">

                            <input type="hidden"
                                   name="authorization_id"
                                   value="{{ $grant->id }}">

                            <input type="hidden"
                                   name="operation"
                                   value="revoke">

                            <p class="text-sm text-gray-500">
                                {{ __('Revocation prevents new submissions. Existing payment history is preserved.') }}
                            </p>

                            <input type="password"
                                   name="password"
                                   autocomplete="current-password"
                                   placeholder="{{ __('Confirm your password') }}"
                                   required
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900">

                            <button type="submit"
                                    class="rounded-lg border border-red-600 px-4 py-2 text-sm font-semibold text-red-600">
                                {{ __('Revoke authorization') }}
                            </button>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <div class="rounded-xl border p-8 text-center text-sm text-gray-500">
                {{ __('No payment authorizations found.') }}
            </div>
        @endforelse

        {{ $grants->links() }}
    </section>
</div>
@endsection
