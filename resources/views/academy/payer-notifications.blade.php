<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Notifications</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body>
    <main style="max-width:760px;margin:24px auto;padding:16px;overflow-wrap:anywhere">

        <a href="{{ route('academy.payer.index') }}">
            &larr; Back to Payments
        </a>

        <h1>Notifications</h1>

        <p>{{ $unread }} unread notifications</p>

        @if($unread > 0)
            <form method="POST"
                  action="{{ route('academy.payer.notifications.read-all') }}">
                @csrf
                <button type="submit">Mark all as read</button>
            </form>
        @endif

        @forelse($notifications as $notification)

            <article style="padding:16px 0;border-bottom:1px solid currentColor">

                <small>{{ $notification->academy_name }}</small>

                <h2 style="font-size:18px">
                    {{ $notification->title }}
                </h2>

                <p>{{ $notification->message }}</p>

                <small>{{ $notification->created_at }}</small>

                @if($notification->read_at === null)
                    <form method="POST"
                          action="{{ route('academy.payer.notifications.read', $notification->id) }}"
                          style="margin-top:12px">
                        @csrf
                        <button type="submit">Mark as read</button>
                    </form>
                @else
                    <p><small>Read</small></p>
                @endif

            </article>

        @empty

            <p>No notifications to display.</p>

        @endforelse

        {{ $notifications->links() }}

    </main>
</body>
</html>
