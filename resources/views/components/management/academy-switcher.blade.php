@php
    $switchUser = auth()->user();

    $switchAllowed =
        config('organization.authorization_enabled', false)
        && config('organization.switching_enabled', false)
        && $switchUser instanceof \App\Models\User
        && $switchUser->isActive()
        && ! $switchUser->must_change_password
        && request()->hasSession()
        && ! request()->session()->exists(config('platform.session_key'));

    $switchRoute = null;
    $switchAcademies = collect();

    if ($switchAllowed) {
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $candidate) {
            if (
                $candidate->getActionName()
                    === \App\Http\Controllers\Auth\OrganizationSwitchController::class.'@store'
                && in_array('POST', $candidate->methods(), true)
                && $candidate->getName()
            ) {
                $switchRoute = $candidate->getName();
                break;
            }
        }

        if ($switchRoute) {
            $switchAcademies = app(
                \App\Services\OrganizationContext::class
            )->availableOrganizations($switchUser);
        }
    }
@endphp

@if($switchAllowed && $switchRoute && $switchAcademies->count() > 1)
    <form method="POST"
          action="{{ route($switchRoute) }}"
          class="academy-switcher">
        @csrf

        <label for="management-academy-switch"
               data-en="Switch Academy"
               data-zh="切换道馆">
            Switch Academy
        </label>

        <select id="management-academy-switch"
                name="organization_id"
                required>
            <option value="" disabled
                    @selected(!request()->attributes->get('organization_id'))>
                Select Academy / 选择道馆
            </option>

            @foreach($switchAcademies as $switchAcademy)
                <option value="{{ $switchAcademy->id }}"
                        @selected(
                            (int) $switchAcademy->id
                            === request()->attributes->get('organization_id')
                        )>
                    {{ $switchAcademy->name }}
                </option>
            @endforeach
        </select>

        <button type="submit"
                data-en="Switch"
                data-zh="切换">
            Switch
        </button>
    </form>
@endif
