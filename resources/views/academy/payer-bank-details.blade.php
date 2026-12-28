<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('Bank transfer details') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body class="min-h-screen bg-gray-50 text-gray-900 dark:bg-gray-950 dark:text-gray-100">
<main class="mx-auto max-w-lg space-y-5 px-4 py-8">
    <a href="{{ route('academy.payer.index') }}"
       class="text-sm font-medium text-red-600">
        {{ __('Back to my payments') }}
    </a>

    <section class="space-y-5 rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
        <div>
            <h1 class="text-xl font-semibold">
                {{ __('Bank transfer details') }}
            </h1>

            <p class="mt-1 text-sm text-gray-500">
                {{ $details['academy_name'] }}
            </p>
        </div>

        <dl class="space-y-4 text-sm">
            <div>
                <dt class="text-gray-500">{{ __('Invoice') }}</dt>
                <dd>{{ $details['invoice_number'] }}</dd>
            </div>

            <div>
                <dt class="text-gray-500">{{ __('Outstanding amount') }}</dt>
                <dd class="text-2xl font-semibold">
                    {{ $details['currency'] }}
                    {{ number_format($details['outstanding_minor'] / 100, 2) }}
                </dd>
            </div>

            <div class="border-t pt-4 dark:border-gray-700">
                <dt class="text-gray-500">{{ __('Bank name') }}</dt>
                <dd class="font-medium">{{ $details['bank_name'] }}</dd>
            </div>

            <div>
                <dt class="text-gray-500">{{ __('Account holder') }}</dt>
                <dd class="font-medium">{{ $details['account_holder'] }}</dd>
            </div>

            <div>
                <dt class="text-gray-500">{{ __('Account number') }}</dt>
                <dd class="select-all break-all text-xl font-semibold tabular-nums">
                    {{ $details['account_number'] }}
                </dd>
            </div>
        </dl>

        <div class="rounded-lg border border-amber-300 p-3 text-sm">
            {{ __('Verify the recipient name in your banking app before transferring. Do not transfer more than the outstanding amount.') }}
        </div>

        <p class="text-sm text-gray-500">
            {{ __('After transferring, return to My payments and upload your transfer receipt. Payment is confirmed only after the recipient verifies actual receipt.') }}
        </p>

        <a href="{{ route('academy.payer.index') }}"
           class="block rounded-lg bg-red-600 px-4 py-3 text-center text-sm font-semibold text-white">
            {{ __('Return to my payments') }}
        </a>
    </section>
</main>
</body>
</html>
