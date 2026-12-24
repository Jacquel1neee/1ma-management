@extends('layouts.auth')

@section('title', 'Switch Role | 1MA Digital')

@section('content')

@php
    $context = app(\App\Services\ActiveRoleContext::class);
    $user = auth()->user();
    if (config('organization.authorization_enabled', false)) {
        $authorization = app(\App\Services\OrganizationAuthorization::class);
        $roles = $authorization->availableRoles($user, request()->session());
        $current = $authorization->role($user, request()->session());
    } else {
        $roles = $context->availableRoles($user);
        $current = $context->resolve($user, request()->session());
    }
$platformEnabled = config('platform.monitoring_enabled', false);

    $platformAvailable = $platformEnabled
        && app(\App\Services\PlatformDeveloperAuthorization::class)
            ->eligible($user);

    if ($platformEnabled) {
        $roles = $roles
            ->reject(fn ($role) => $role === 'developer')
            ->values();
    }
@endphp

<section class="auth-content">

    <h1 data-en="Switch role"
        data-zh="切换身份">
        Switch role
    </h1>

    <p class="auth-description">
        {{ $user->name }}
    </p>

    <p class="auth-description"
       data-en="Choose the role you want to use."
       data-zh="请选择你要使用的身份。">
        Choose the role you want to use.
    </p>

    @if($errors->any())
        <div class="role-switch-error" role="alert">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if($roles->isNotEmpty())

        @if($platformAvailable)
            <p class="auth-description"
               data-en="Academy Access"
               data-zh="道馆身份">
                Academy Access
            </p>
        @endif

        <form method="POST"
              action="{{ route('account.role.switch') }}"
              class="auth-form">

            @csrf

            <div class="role-switch-options">

                @foreach($roles as $role)

                    <label class="role-switch-option">

                        <input type="radio"
                               name="role"
                               value="{{ $role }}"
                               @checked(old('role', $current) === $role)
                               required>

                        <span class="role-switch-name">

                            <strong
                                data-en="{{ ucfirst($role) }}"
                                data-zh="{{ config("active-role.roles.{$role}.label_zh", ucfirst($role)) }}">
                                {{ ucfirst($role) }}
                            </strong>

                            @if($current === $role)
                                <small data-en="Current role"
                                       data-zh="当前身份">
                                    Current role
                                </small>
                            @endif

                        </span>

                    </label>

                @endforeach

            </div>

            <label for="role-password"
                   data-en="Confirm your password"
                   data-zh="确认你的密码">
                Confirm your password
            </label>

            <input type="password"
                   id="role-password"
                   name="password"
                   autocomplete="current-password"
                   class="role-switch-password"
                   maxlength="72"
                   required>

            <button type="submit"
                    class="primary-button"
                    data-en="Switch role"
                    data-zh="确认切换">
                Switch role
            </button>

        </form>

    @elseif(!$platformAvailable)

        <p class="auth-description"
           data-en="No roles are assigned to this account."
           data-zh="此账号尚未分配身份。">
            No roles are assigned to this account.
        </p>

    @endif


    @if($platformAvailable)

        <section style="border-top: 1px solid #8885;
                        margin-top: 24px;
                        padding-top: 20px">

            <h2 style="font-weight: 600"
                data-en="Platform Access"
                data-zh="系统身份">
                Platform Access
            </h2>

            <div class="role-switch-option"
                 style="margin: 12px 0">

                <span class="role-switch-name">

                    <strong data-en="Developer"
                            data-zh="开发者">
                        Developer
                    </strong>

                    <small
                        data-en="Technical monitoring only"
                        data-zh="仅限系统技术监控">
                        Technical monitoring only
                    </small>

                </span>

            </div>

            <form method="POST"
                  action="{{ route('platform.enter') }}"
                  class="auth-form">

                @csrf

                <label for="platform-entry-password"
                       data-en="Confirm your password"
                       data-zh="确认你的密码">
                    Confirm your password
                </label>

                <input type="password"
                       id="platform-entry-password"
                       name="password"
                       autocomplete="current-password"
                       class="role-switch-password"
                       maxlength="72"
                       required>

                <button type="submit"
                        class="primary-button"
                        data-en="Enter Platform"
                        data-zh="进入系统监控">
                    Enter Platform
                </button>

            </form>

        </section>

    @endif

    <a href="{{ route('dashboard') }}"
       class="role-switch-back"
       data-en="Back to dashboard"
       data-zh="返回首页">
        Back to dashboard
    </a>

    <form method="POST"
          action="{{ route('logout') }}"
          class="auth-form">
        @csrf

        <button type="submit"
                class="role-switch-back"
                data-en="Sign out"
                data-zh="退出登录">
            Sign out
        </button>
    </form>

</section>

@endsection
