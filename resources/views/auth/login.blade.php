@extends('layouts.auth')

@section('title', 'Sign In | 1MA Digital')

@section('content')

@php
    $portalChoice = request()->query('portal') === 'admin'
        ? 'admin'
        : 'member';
@endphp

<section class="auth-content" data-ui="portal-login">

    <div data-ui="portal-welcome"
         style="margin:0 0 20px;text-align:center">

        <strong style="display:block;font-size:21px;font-weight:750;letter-spacing:-.5px"
                data-en="Welcome back."
                data-zh="欢迎回来。">
            Welcome back.
        </strong>

        <p class="auth-description"
           style="margin:7px 0 0"
           data-en="Sign in to your 1MA Digital account."
           data-zh="登录你的 1MA Digital 账号。">
            Sign in to your 1MA Digital account.
        </p>

    </div>


    <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;padding:5px;border-radius:14px;background:var(--background);margin-bottom:24px">

        <a href="{{ route('login',['portal'=>'member']) }}"
           style="padding:11px 8px;border-radius:10px;text-decoration:none;text-align:center;font-size:13px;font-weight:650;{{ $portalChoice === 'member' ? 'background:var(--surface);color:var(--text);box-shadow:0 2px 8px #0001' : 'color:var(--muted)' }}"
           @if($portalChoice === 'member') aria-current="page" @endif>
            Parent &amp; Student
        </a>

        <a href="{{ route('login',['portal'=>'admin']) }}"
           style="padding:11px 8px;border-radius:10px;text-decoration:none;text-align:center;font-size:13px;font-weight:650;{{ $portalChoice === 'admin' ? 'background:var(--surface);color:var(--text);box-shadow:0 2px 8px #0001' : 'color:var(--muted)' }}"
           @if($portalChoice === 'admin') aria-current="page" @endif>
            Admin
        </a>

    </div>

    @if($portalChoice === 'admin')
        <h1 data-en="Admin Portal" data-zh="管理后台">
            Admin Portal
        </h1>


    @else
        <h1 style="font-size:25px"
            data-en="Parent &amp; Student Portal"
            data-zh="家长与学生中心">
            Parent &amp; Student Portal
        </h1>


    @endif

    @include('components.portal-login-form')

    <div class="auth-divider"></div>

    <a href="{{ url('/') }}"
       class="role-switch-back"
       data-en="← Back to website"
       data-zh="← 返回官网">
        ← Back to website
    </a>

</section>

@endsection
