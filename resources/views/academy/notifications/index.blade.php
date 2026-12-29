@extends('academy.attendance.layout')

@section('title', 'Notifications | 1MA Digital')

@section('academy-content')

<div class="dashboard-panel panel">

    <h1 data-en="Notifications" data-zh="通知中心">
        Notifications
    </h1>

    <p data-en="Your academy updates and payment notifications."
       data-zh="查看道馆动态与付款通知。">
        Your academy updates and payment notifications.
    </p>

    <p>
        <strong>{{ $unread }}</strong>
        <span data-en="unread notifications" data-zh="条未读通知">
            unread notifications
        </span>
    </p>

    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">

        <a href="{{ route('academy.notifications.index') }}"
           @if($filter === 'all') aria-current="page" @endif>
            <span data-en="All" data-zh="全部">All</span>
        </a>

        <a href="{{ route('academy.notifications.index', ['filter' => 'unread']) }}"
           @if($filter === 'unread') aria-current="page" @endif>
            <span data-en="Unread" data-zh="未读">Unread</span>
        </a>

        @if($unread > 0)
            <form method="POST"
                  action="{{ route('academy.notifications.read-all') }}">
                @csrf

                <button type="submit"
                        class="btn btn-secondary"
                        data-en="Mark all as read"
                        data-zh="全部标记为已读">
                    Mark all as read
                </button>
            </form>
        @endif

    </div>

</div>

@forelse($notifications as $notification)

    <article class="dashboard-panel panel"
             style="margin-top:12px;overflow-wrap:anywhere">

        <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">

            <strong>{{ $notification->title }}</strong>

            @if($notification->read_at === null)
                <span data-en="Unread" data-zh="未读">
                    ● Unread
                </span>
            @else
                <small data-en="Read" data-zh="已读">Read</small>
            @endif

        </div>

        <p>{{ $notification->message }}</p>

        <small>{{ $notification->created_at }}</small>

        @if($notification->read_at === null)

            <form method="POST"
                  action="{{ route('academy.notifications.read', ['notification' => $notification->id]) }}"
                  style="margin-top:12px">
                @csrf

                <button type="submit"
                        class="btn btn-secondary"
                        data-en="Mark as read"
                        data-zh="标记为已读">
                    Mark as read
                </button>

            </form>

        @endif

    </article>

@empty

    <div class="dashboard-panel panel" style="margin-top:12px">

        <x-management.icon name="bell" />

        <p data-en="No notifications to display."
           data-zh="暂无通知。">
            No notifications to display.
        </p>

    </div>

@endforelse

@if($notifications->hasPages())
    <div style="margin-top:16px">
        {{ $notifications->links() }}
    </div>
@endif

@endsection
