@extends('layouts.management')

@section('title', 'Account Created | 1MA Digital')

@section('content')

<section class="staff-page">

    <div class="staff-heading">
        <h1 data-en="Account created"
            data-zh="账号创建成功">
            Account created
        </h1>

        <p data-en="The new staff account is ready."
           data-zh="新员工账号已准备就绪。">
            The new staff account is ready.
        </p>
    </div>

    <div class="staff-create-panel staff-create-form">

        <label>
            <span data-en="Full name"
                  data-zh="姓名">
                Full name
            </span>
            <strong>{{ $staff->name }}</strong>
        </label>

        <label>
            <span data-en="Email address"
                  data-zh="电子邮箱">
                Email address
            </span>
            <strong>{{ $staff->email }}</strong>
        </label>

        <label>
            <span data-en="Account role"
                  data-zh="账号身份">
                Account role
            </span>
            <strong>@if(config('organization.authorization_enabled', false))
                    {{ ucfirst($createdRole) }}
                @else
                    {{ ucfirst($staff->getRoleNames()->first()) }}
                @endif</strong>
        </label>

        <label>
            <span data-en="Temporary password"
                  data-zh="临时密码">
                Temporary password
            </span>

            <input type="text"
                   value="{{ $temporaryPassword }}"
                   readonly
                   autocomplete="off"
                   spellcheck="false">
        </label>

        <div class="staff-create-note">
            <strong data-en="Important"
                    data-zh="重要提醒">
                Important
            </strong>

            <p data-en="Copy this password now and share it privately with the staff member. It will not be available again from the staff directory."
               data-zh="请现在复制密码并私下交给员工。之后无法从员工列表重新查看此密码。">
                Copy this password now and share it privately with
                the staff member. It will not be available again
                from the staff directory.
            </p>
        </div>

        @can('staff-policy.view-any')
            <a href="{{ route('admin.staff.index') }}"
               class="staff-create-submit"
               data-en="Back to staff directory"
               data-zh="返回员工列表">
                Back to staff directory
            </a>
        @else
            <a href="{{ route('admin.dashboard') }}"
               class="staff-create-submit"
               data-en="Back to dashboard"
               data-zh="返回首页">
                Back to dashboard
            </a>
        @endcan

        <a href="{{ route('admin.staff.create') }}"
           class="staff-create-cancel"
           data-en="Add another staff member"
           data-zh="继续添加员工">
            Add another staff member
        </a>

    </div>
</section>

@endsection
