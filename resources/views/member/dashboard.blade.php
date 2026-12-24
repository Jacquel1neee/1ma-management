@extends('layouts.auth')

@section('title', 'Member Portal | 1MA Digital')

@section('content')

<section class="auth-content">

    <h1 data-en="Member Portal"
        data-zh="会员中心">
        Member Portal
    </h1>

    <p class="auth-description">
        {{ auth()->user()->name }}
    </p>

    <div class="auth-divider"></div>

    <p class="auth-description"
       data-en="Your member portal is coming soon."
       data-zh="会员中心即将开放。">
        Your member portal is coming soon.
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
