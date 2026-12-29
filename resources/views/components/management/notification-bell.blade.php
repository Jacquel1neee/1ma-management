@php
    $academyNotificationHeader = app(
        \App\Services\AcademyNotificationInbox::class
    )->header(request());
@endphp

@if($academyNotificationHeader !== null)

    <a href="{{ route('academy.notifications.index') }}"
       class="header-icon-button"
       style="position:relative"
       aria-label="Notifications, {{ $academyNotificationHeader['unread'] }} unread">

        <x-management.icon name="bell" />

        @if($academyNotificationHeader['unread'] > 0)

            <span style="position:absolute;top:0;right:0;background:#df2029;color:white;border-radius:999px;min-width:17px;height:17px;padding:0 4px;font-size:10px;display:flex;align-items:center;justify-content:center"
                  aria-hidden="true">
                {{ $academyNotificationHeader['unread'] > 99 ? '99+' : $academyNotificationHeader['unread'] }}
            </span>

        @endif

    </a>

@else

@can('notifications.view')

    @if(\Illuminate\Support\Facades\Route::has('admin.notifications.index'))

        <a href="{{ route('admin.notifications.index') }}"
           class="header-icon-button"
           aria-label="Notifications">

            <x-management.icon name="bell" />

        </a>

    @else

        <button type="button"
                class="header-icon-button"
                aria-label="Notifications coming soon"
                title="Notifications coming soon"
                disabled>

            <x-management.icon name="bell" />

        </button>

    @endif

@endcan

@endif
