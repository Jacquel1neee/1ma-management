<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">

    <title>Academy Invitations | 1MA Digital</title>

    <style>
        :root {
            color-scheme: light dark;
            font-family: system-ui, sans-serif;
        }

        body {
            margin: 0;
            background: Canvas;
            color: CanvasText;
        }

        main {
            width: min(650px, calc(100% - 32px));
            margin: 40px auto;
        }

        header,
        .invitation-card {
            margin-bottom: 20px;
        }

        h1 {
            margin: 12px 0;
            font-size: 27px;
        }

        h2 {
            font-size: 19px;
            margin: 0 0 8px;
        }

        .invitation-card {
            padding: 20px;
            border: 1px solid #8885;
            border-radius: 14px;
        }

        .metadata {
            opacity: .75;
            line-height: 1.8;
            margin-bottom: 18px;
        }

        label {
            display: block;
            font-size: 14px;
            margin-bottom: 8px;
        }

        input {
            box-sizing: border-box;
            width: 100%;
            padding: 12px;
            border: 1px solid #8888;
            border-radius: 8px;
            background: Canvas;
            color: CanvasText;
            font: inherit;
        }

        button {
            width: 100%;
            padding: 12px;
            margin-top: 12px;
            border: 0;
            border-radius: 8px;
            background: #202020;
            color: #fff;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }

        a {
            color: inherit;
        }

        .error {
            color: #c64242;
        }

        .pagination {
            display: flex;
            justify-content: space-between;
            margin-top: 24px;
        }
    </style>
</head>
<body>
<main>
    <header>
        <a href="{{ route('dashboard', ['skip_invitations' => 1]) }}">
            ← Back to dashboard
        </a>

        <h1>Academy Invitations</h1>

        <p>
            Review invitations sent to your account.
            Accepting an invitation adds the specified
            role to that academy only.
        </p>
    </header>

    @if ($errors->any())
        <div role="alert" class="error">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @forelse ($invitations as $invitation)
        <article class="invitation-card">
            <h2>
                {{ $invitation->organization?->name ?? 'Academy' }}
            </h2>

            <div class="metadata">
                Role: {{ ucfirst($invitation->role) }}
                <br>

                Expires:
                {{ $invitation->expires_at->format('d M Y, H:i') }}
            </div>

            <form method="POST"
                  action="{{ route('academy.invitations.accept', $invitation->id) }}">
                @csrf

                <label for="password-{{ $invitation->id }}">
                    Confirm your password
                </label>

                <input type="password"
                       id="password-{{ $invitation->id }}"
                       name="password"
                       maxlength="72"
                       autocomplete="current-password"
                       required>

                <button type="submit">
                    Accept invitation
                </button>
            </form>
        </article>
    @empty
        <article class="invitation-card">
            <h2>No pending invitations</h2>
            <p>
                New academy invitations will appear here.
            </p>
        </article>
    @endforelse

    @if ($invitations->hasPages())
        <nav class="pagination"
             aria-label="Invitation pages">

            <div>
                @if ($invitations->previousPageUrl())
                    <a href="{{ $invitations->previousPageUrl() }}">
                        Previous
                    </a>
                @endif
            </div>

            <span>
                {{ $invitations->currentPage() }}
                /
                {{ $invitations->lastPage() }}
            </span>

            <div>
                @if ($invitations->nextPageUrl())
                    <a href="{{ $invitations->nextPageUrl() }}">
                        Next
                    </a>
                @endif
            </div>
        </nav>
    @endif
</main>
</body>
</html>
