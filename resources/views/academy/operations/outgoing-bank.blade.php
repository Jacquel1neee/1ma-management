<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Receiving Bank Details</title>
    <style>
        :root {
            color-scheme: light dark;
            font-family: system-ui, sans-serif;
        }
        body {
            margin: 0;
            padding: 24px;
        }
        main {
            max-width: 540px;
            margin: 24px auto;
        }
        section {
            border: 1px solid #8885;
            border-radius: 16px;
            padding: 24px;
        }
        dt {
            font-size: 13px;
            opacity: .75;
            margin-top: 20px;
        }
        dd {
            margin: 5px 0 0;
            font-size: 18px;
            font-weight: 600;
            overflow-wrap: anywhere;
        }
        .notice {
            border-left: 3px solid #df2029;
            padding: 12px;
            line-height: 1.6;
            font-size: 14px;
        }
        a {
            display: inline-block;
            margin-top: 20px;
            color: inherit;
        }
    </style>
</head>
<body>
<main>
    <h1>Receiving Bank Details</h1>

    <p>{{ $details['organization_name'] }}</p>

    <section>
        <dl>
            <dt>Payment obligation</dt>
            <dd>{{ $details['obligation_number'] }}</dd>

            <dt>Outstanding amount</dt>
            <dd>
                {{ $details['currency'] }}
                {{ number_format($details['outstanding_minor'] / 100, 2) }}
            </dd>

            <dt>Bank</dt>
            <dd>{{ $details['bank_name'] }}</dd>

            <dt>Account holder</dt>
            <dd>{{ $details['account_holder'] }}</dd>

            <dt>Account number</dt>
            <dd>{{ $details['account_number'] }}</dd>
        </dl>

        <p class="notice">
            Verify the account holder and amount before transferring.
            Viewing these details does not initiate a transfer or
            record a completed payment. Your access has been audited.
        </p>

        <a href="{{ route('academy.operations.outgoing.index') }}">
            Return to Outgoing Payments
        </a>
    </section>
</main>
</body>
</html>
