@php
    $academyBranding = app(\App\Services\AcademyBrandingService::class);
    $brandingOrganization = $academyBranding->organization(request());
    $academyLightLogo = $brandingOrganization
        ? $academyBranding->logoUrl(request(), 'light')
        : null;
    $academyDarkLogo = $brandingOrganization
        ? $academyBranding->logoUrl(request(), 'dark')
        : null;
@endphp


<style>
.management-sidebar .sidebar-navigation {
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-width: thin;
    padding-bottom: 16px;
}
.management-sidebar .sidebar-link {
    flex-shrink: 0;
    min-height: 44px;
}
.management-sidebar .sidebar-link.active {
    font-weight: 700;
}
.management-sidebar .sidebar-brand {
    flex-shrink: 0;
}
.management-sidebar .sidebar-bottom {
    flex-shrink: 0;
}
@media (max-height: 850px) {
    .management-sidebar .sidebar-logo {
        height: 68px;
        width: 130px;
    }
    .management-sidebar .sidebar-brand {
        padding-bottom: 12px;
    }
    .management-sidebar .sidebar-link {
        min-height: 40px;
        padding-top: 9px;
        padding-bottom: 9px;
    }
}
</style>

<aside class="management-sidebar">

    <a href="{{ route('admin.dashboard') }}"
       class="sidebar-brand">

        @if(!$brandingOrganization)
<img
            src="{{ asset('images/branding/logo-light-normalized.png') }}"
            class="sidebar-logo logo-light"
            alt="One Martial Art">
@elseif($academyLightLogo)
<img
            src="{{ $academyLightLogo }}"
            class="sidebar-logo logo-light"
            alt="{{ $brandingOrganization->name }}">
@endif

        @if(!$brandingOrganization)
<img
            src="{{ asset('images/branding/logo-dark-normalized.png') }}"
            class="sidebar-logo logo-dark"
            alt="One Martial Art">
@elseif($academyDarkLogo)
<img
            src="{{ $academyDarkLogo }}"
            class="sidebar-logo logo-dark"
            alt="{{ $brandingOrganization->name }}">
@endif

        @if($brandingOrganization)
<strong>{{ $brandingOrganization->name }}</strong>
@endif
<span class="sidebar-brand-caption">
            MANAGEMENT SYSTEM
        </span>

    </a>

    <div class="sidebar-section-label"
         data-en="WORKSPACE"
         data-zh="管理工作台">
        WORKSPACE
    </div>

    <nav class="sidebar-navigation">

        @foreach(
            app(\App\Services\ManagementNavigationService::class)
                ->items(request(), config('management.navigation', []))
            as $item
        )

            @if($item['available'])

                <a href="{{ route($item['route']) }}"
                   class="sidebar-link {{ $item['active'] ? 'active' : '' }}"
                   @if($item['active'])
                       aria-current="page"
                   @endif>

                    <x-management.icon :name="$item['icon']" />

                    <span data-en="{{ $item['label'] }}"
                          data-zh="{{ $item['zh'] }}">
                        {{ $item['label'] }}
                    </span>

                </a>

            @endif

        @endforeach

    </nav>

    <div class="sidebar-bottom">

        <div class="sidebar-branch">

            <span class="branch-indicator"></span>

            <div>
                <strong>{{ $brandingOrganization?->name ?? '1MA Digital' }}</strong>
                @if($brandingOrganization)
                    <small>{{ $brandingOrganization->timezone }}</small>
                @endif
            </div>

        </div>

        <small class="sidebar-version">
            1MA Digital · v0.1.0
        </small>

    </div>

</aside>
