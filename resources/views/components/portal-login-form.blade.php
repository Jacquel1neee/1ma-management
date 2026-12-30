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
