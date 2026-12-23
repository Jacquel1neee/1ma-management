@extends('layouts.auth')

@section('title', 'Sign In | 1MA Digital')

@section('content')

<section class="auth-content">

    <h1 data-en="Welcome back."
        data-zh="欢迎回来。">
        Welcome back.
    </h1>

    <p class="auth-description"
       data-en="Sign in to your 1MA Digital account."
       data-zh="登录你的 1MA Digital 账号。">
        Sign in to your 1MA Digital account.
    </p>

    @if ($errors->any())
        <div class="auth-error" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form method="POST"
          action="{{ route('login.store') }}"
          class="auth-form">

        @csrf

        <div class="form-group">

            <label for="email"
                   data-en="Email address"
                   data-zh="电子邮箱">
                Email address
            </label>

            <input
                id="email"
                name="email"
                type="email"
                value="{{ old('email') }}"
                placeholder="you@example.com"
                autocomplete="email"
                required
            >

        </div>

        <div class="form-group">

            <label for="password"
                   data-en="Password"
                   data-zh="密码">
                Password
            </label>

            <div class="password-field">

                <input
                    id="password"
                    name="password"
                    type="password"
                    placeholder="••••••••"
                    autocomplete="current-password"
                    required
                >

                <button type="button"
                        id="password-toggle"
                        class="password-toggle">
                    Show
                </button>

            </div>

        </div>

        <label class="remember-me">

            <input type="checkbox"
                   name="remember"
                   value="1"
                   @checked(old('remember'))>

            <span data-en="Remember me"
                  data-zh="记住我的登录状态">
                Remember me
            </span>

        </label>

        <button type="submit"
                class="primary-button"
                data-en="Sign in"
                data-zh="登录">
            Sign in
        </button>

    </form>

    <div class="auth-divider"></div>

    <p class="auth-coming-soon"
       data-en="New to One Martial Art?"
       data-zh="想加入一武館？">
        New to One Martial Art?
    </p>

    <p class="auth-description"
       data-en="Online trial class applications are coming soon."
       data-zh="线上试课申请功能即将开放。">
        Online trial class applications are coming soon.
    </p>

</section>

@endsection
