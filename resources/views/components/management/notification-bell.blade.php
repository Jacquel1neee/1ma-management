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
