@extends('layouts.auth')

@section('title', 'Secure Your Account | 1MA Digital')

@section('content')

<section class="auth-content force-password-content">

    <div class="security-heading-icon" aria-hidden="true">
        <svg width="28" height="28" viewBox="0 0 24 24"
             fill="none" stroke="currentColor"
             stroke-width="1.7"
             stroke-linecap="round"
             stroke-linejoin="round">
            <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>
            <path d="m9 12 2 2 4-4"/>
        </svg>
    </div>

    <h1 data-en="Secure your account"
        data-zh="保护你的账号">
        Secure your account
    </h1>

    <p class="auth-description"
       data-en="Before getting started, please change your temporary password."
       data-zh="开始使用系统之前，请先修改你的临时密码。">
        Before getting started, please change your temporary password.
    </p>

    @if ($errors->any())
        <div class="auth-error" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form method="POST"
          action="{{ route('password.force.update') }}"
          class="auth-form"
          id="force-password-form">

        @csrf

        <div class="form-group">

            <label for="current_password"
                   data-en="Current password"
                   data-zh="当前密码">
                Current password
            </label>

            <input id="current_password"
                   name="current_password"
                   type="password"
                   autocomplete="current-password"
                   maxlength="72"
                   required>

        </div>

        <div class="form-group">

            <label for="password"
                   data-en="New password"
                   data-zh="新密码">
                New password
            </label>

            <input id="password"
                   name="password"
                   type="password"
                   autocomplete="new-password"
                   minlength="12"
                   maxlength="72"
                   required>

        </div>

        <div class="form-group">

            <label for="password_confirmation"
                   data-en="Confirm new password"
                   data-zh="确认新密码">
                Confirm new password
            </label>

            <input id="password_confirmation"
                   name="password_confirmation"
                   type="password"
                   autocomplete="new-password"
                   maxlength="72"
                   required>

        </div>

        <label class="remember-me">
            <input type="checkbox"
                   id="show-all-passwords">

            <span data-en="Show passwords"
                  data-zh="显示密码">
                Show passwords
            </span>
        </label>

        <div class="password-requirements">

            <p class="requirements-title"
               data-en="Password requirements"
               data-zh="密码要求">
                Password requirements
            </p>

            <ul class="requirements-list">

                <li data-password-rule="length">
                    <span class="requirement-indicator"></span>
                    <span data-en="At least 12 characters"
                          data-zh="至少 12 个字符">
                        At least 12 characters
                    </span>
                </li>

                <li data-password-rule="letters">
                    <span class="requirement-indicator"></span>
                    <span data-en="Contains letters"
                          data-zh="包含字母">
                        Contains letters
                    </span>
                </li>

                <li data-password-rule="numbers">
                    <span class="requirement-indicator"></span>
                    <span data-en="Contains numbers"
                          data-zh="包含数字">
                        Contains numbers
                    </span>
                </li>

                <li data-password-rule="different">
                    <span class="requirement-indicator"></span>
                    <span data-en="Different from current password"
                          data-zh="与当前密码不同">
                        Different from current password
                    </span>
                </li>

                <li data-password-rule="match">
                    <span class="requirement-indicator"></span>
                    <span data-en="Passwords match"
                          data-zh="两次密码一致">
                        Passwords match
                    </span>
                </li>

                <li data-password-rule="maximum">
                    <span class="requirement-indicator"></span>
                    <span data-en="No more than 72 bytes"
                          data-zh="不超过 72 字节">
                        No more than 72 bytes
                    </span>
                </li>

            </ul>

        </div>

        <button type="submit"
                class="primary-button"
                id="force-password-submit"
                data-en="Update password & continue"
                data-zh="更新密码并继续">
            Update password & continue
        </button>

    </form>

    <form method="POST"
          action="{{ route('logout') }}"
          class="force-password-logout">

        @csrf

        <button type="submit"
                class="secondary-text-button"
                data-en="Sign out"
                data-zh="退出登录">
            Sign out
        </button>

    </form>

</section>

@endsection
