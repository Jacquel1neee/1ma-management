@extends('layouts.auth')

@section('title', 'Dashboard | 1MA Digital')

@section('content')

<section class="auth-content">

    <h1 data-en="Welcome to 1MA Digital."
        data-zh="欢迎来到 1MA Digital。">
        Welcome to 1MA Digital.
    </h1>

    <p class="auth-description">
        {{ auth()->user()->name }}
    </p>

    <p class="auth-description">
        {{ auth()->user()->email }}
    </p>

    <div class="auth-divider"></div>

    <p class="auth-description"
       data-en="You have successfully signed in."
       data-zh="你已成功登录系统。">
        You have successfully signed in.
    </p>


        <a href="{{ route('account.role.select') }}"
           class="role-switch-back"
           data-en="Switch role"
           data-zh="切换身份">
            Switch role
        </a>

        <form method="POST"
          action="{{ route('logout') }}"
          class="auth-form">

        @csrf

        <button type="submit"
                class="primary-button"
                data-en="Sign out"
                data-zh="退出登录">
            Sign out
        </button>

    </form>

</section>

@endsection
