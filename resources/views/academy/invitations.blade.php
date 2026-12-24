<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">
    <title>Academy Invitations | 1MA Digital</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <main class="mx-auto max-w-xl space-y-4 p-5">
        <h1 class="text-2xl font-semibold">
            Academy Invitations / 道馆邀请
        </h1>

        <p class="text-sm">
            Your account ID: {{ auth()->id() }}
        </p>

        <a href="{{ url('/dashboard') }}">
            Back to Dashboard
        </a>

        @if($errors->any())
            <div role="alert" class="rounded-lg border p-3">
                @foreach($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        @forelse($invitations as $invitation)
            <section class="space-y-3 rounded-xl border p-4">
                <p>Invitation #{{ $invitation->id }}</p>

                <p>
                    Academy ID:
                    {{ $invitation->organization_id }}
                </p>

                <p>
                    Role: {{ ucfirst($invitation->role) }}
                </p>

                <p>
                    Expires: {{ $invitation->expires_at }}
                </p>

                <form method="POST"
                      action="{{ route('academy.invitations.accept', $invitation->id) }}"
                      class="grid gap-3">
                    @csrf

                    <label>
                        Confirm your password
                        <input type="password" name="password"
                               autocomplete="current-password"
                               required
                               class="block w-full rounded-lg border p-2">
                    </label>

                    <button class="rounded-lg border p-3">
                        Accept Invitation
                    </button>
                </form>
            </section>
        @empty
            <p>No pending invitations.</p>
        @endforelse
    </main>
</body>
</html>
