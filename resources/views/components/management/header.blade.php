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

        <style>
            .management-header .admin-view-site {
                display:inline-flex;
                justify-content:center;
                align-items:center;
                gap:8px;
                min-height:42px;
                padding:0 15px;
                border:1px solid var(--border,#8884);
                border-radius:11px;
                text-decoration:none;
                color:inherit;
                font-size:13px;
                font-weight:600;
                white-space:nowrap;
                flex-shrink:0;
            }

            .management-header .admin-view-site:hover {
                color:var(--brand,#d7192c);
                border-color:var(--brand,#d7192c);
            }

            .management-header .admin-view-site:focus-visible {
                outline:3px solid var(--brand,#d7192c);
                outline-offset:3px;
            }

            @media(max-width:850px) {
                .management-header .admin-view-site {
                    width:38px;
                    min-height:38px;
                    padding:0;
                }

                .management-header .admin-view-site span {
                    display:none;
                }
            }
        </style>

        <a href="{{ url('/') }}"
           class="admin-view-site"
           data-ui="admin-view-site"
           target="_blank"
           rel="noopener noreferrer"
           title="View Site"
           aria-label="View Site">

            <svg width="18"
                 height="18"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.8"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">

                <path d="M14 3h7v7M21 3L10 14"/>
                <path d="M10 4H5a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h13a2 2 0 0 0 2-2v-5"/>

            </svg>

            <span data-en="View Site" data-zh="查看官网">
                View Site
            </span>

        </a>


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
