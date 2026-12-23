<header class="management-header">

    <div class="header-brand">

        <div class="mobile-header-brand">

            <img
                src="{{ asset('images/branding/logo-light-normalized.png') }}"
                class="mobile-brand-logo logo-light"
                alt="One Martial Art">

            <img
                src="{{ asset('images/branding/logo-dark-normalized.png') }}"
                class="mobile-brand-logo logo-dark"
                alt="One Martial Art">

        </div>

        <div class="header-title">

            <strong>1MA Digital</strong>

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
                        {{ auth()->user()->getRoleNames()->map(
                            fn ($role) => ucfirst($role)
                        )->implode(' / ') }}
                    </small>

                </span>

            </summary>

            <div class="profile-dropdown">

                <div class="profile-dropdown-info">

                    <strong>{{ auth()->user()->name }}</strong>

                    <small>{{ auth()->user()->email }}</small>

                </div>

                @if(auth()->user()->hasAnyRole([
                    'parent', 'student', 'customer'
                ]))

                    <a href="{{ route('member.dashboard') }}"
                       class="profile-menu-item">

                        <x-management.icon name="users" />

                        <span data-en="Member Portal"
                              data-zh="会员中心">
                            Member Portal
                        </span>

                    </a>

                @endif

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
