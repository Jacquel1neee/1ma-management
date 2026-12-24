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

<header class="management-header">

    <div class="header-brand">

        <div class="mobile-header-brand">

            @if(!$brandingOrganization)
<img
                src="{{ asset('images/branding/logo-light-normalized.png') }}"
                class="mobile-brand-logo logo-light"
                alt="One Martial Art">
@elseif($academyLightLogo)
<img
                src="{{ $academyLightLogo }}"
                class="mobile-brand-logo logo-light"
                alt="{{ $brandingOrganization->name }}">
@endif

            @if(!$brandingOrganization)
<img
                src="{{ asset('images/branding/logo-dark-normalized.png') }}"
                class="mobile-brand-logo logo-dark"
                alt="One Martial Art">
@elseif($academyDarkLogo)
<img
                src="{{ $academyDarkLogo }}"
                class="mobile-brand-logo logo-dark"
                alt="{{ $brandingOrganization->name }}">
@endif

        </div>

        <div class="header-title">

            <strong>{{ $brandingOrganization?->name ?? '1MA Digital' }}</strong>

            <small data-en="Management Portal"
                   data-zh="管理后台">
                Management Portal
            </small>

        </div>

    </div>

    <div class="header-actions">

        <x-shared.language-selector variant="header-icon-button" />

        <button type="button"
                id="theme-toggle"
                class="header-icon-button"
                aria-label="Change theme">
            ☾
        </button>

        <x-management.notification-bell />

        <details class="header-profile">

            <summary class="profile-trigger"
                     aria-label="Account menu">

                <span class="profile-avatar">
                    {{ \Illuminate\Support\Str::upper(
                        \Illuminate\Support\Str::substr(
                            auth()->user()->name, 0, 2
                        )
                    ) }}
                </span>

                <span class="profile-details">

                    <strong>{{ auth()->user()->name }}</strong>

                    <small>
                        {{ ucfirst(request()->attributes->get('active_role') ?? 'Unknown') }}
                    </small>

                </span>

            </summary>

            <div class="profile-dropdown">

                @if(app(\App\Services\AcademyInvitationService::class)->canViewInbox(request()))
                    <a href="{{ route('academy.invitations.inbox') }}"
                       class="profile-menu-item">
                        <x-management.icon name="users" />

                        <span
                            data-en="Academy Invitations"
                            data-zh="道馆邀请">
                            Academy Invitations
                        </span>
                    </a>
                @endif


                <div class="profile-dropdown-info">

                    <strong>{{ auth()->user()->name }}</strong>

                    <small>{{ auth()->user()->email }}</small>

                </div>


                <a href="{{ route('account.role.select') }}"
                   class="profile-menu-item">
                    <x-management.icon name="users" />
                    <span data-en="Switch role"
                          data-zh="切换身份">
                        Switch role
                    </span>
                </a>


                <form method="POST"
                      action="{{ route('logout') }}">

                    @csrf

                    <button type="submit"
                            class="profile-menu-item logout-item">

                        <x-management.icon name="logout" />

                        <span data-en="Sign out"
                              data-zh="退出登录">
                            Sign out
                        </span>

                    </button>

                </form>

            </div>

        </details>

    </div>

</header>
