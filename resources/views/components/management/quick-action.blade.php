@props([
    'label',
    'zh',
    'icon',
    'routeName',
])

@if(\Illuminate\Support\Facades\Route::has($routeName))

    <a href="{{ route($routeName) }}"
       class="dashboard-quick-action">

        <div class="quick-action-icon">
            <x-management.icon :name="$icon" />
        </div>

        <span data-en="{{ $label }}"
              data-zh="{{ $zh }}">
            {{ $label }}
        </span>

        <x-management.icon name="arrow-right" />

    </a>

@else

    <div class="dashboard-quick-action unavailable"
         aria-disabled="true">

        <div class="quick-action-icon">
            <x-management.icon :name="$icon" />
        </div>

        <span data-en="{{ $label }}"
              data-zh="{{ $zh }}">
            {{ $label }}
        </span>

        <small data-en="Soon"
               data-zh="即将">
            Soon
        </small>

    </div>

@endif
