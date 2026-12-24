@extends('layouts.management')

@section('title', 'Add Staff | 1MA Digital')

@section('content')

<section class="staff-page">

    <div class="staff-heading">
        <h1 data-en="Add staff"
            data-zh="添加员工">
            Add staff
        </h1>

        <p data-en="Create a new coach or administrator account."
           data-zh="创建新的教练或管理员账号。">
            Create a new coach or administrator account.
        </p>
    </div>

    <div class="staff-create-panel">

        @if($errors->any())
            <div class="staff-create-error" role="alert">
                @foreach($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <form method="POST"
              action="{{ route('admin.staff.store') }}"
              class="staff-create-form">

            @if(config('organization.authorization_enabled', false))
                <div class="staff-create-note">
                    <strong>
                        {{ request()->attributes->get('organization')?->name }}
                    </strong>

                    <p data-en="Create a new account for this organization. Existing accounts require an invitation."
                       data-zh="为当前道馆创建新账号。已有账号必须通过邀请加入。">
                        Create a new account for this organization.
                        Existing accounts require an invitation.
                    </p>
                </div>
            @endif

            @csrf
            <x-management.organization-context />

            <label>
                <span data-en="Full name"
                      data-zh="姓名">
                    Full name
                </span>

                <input type="text"
                       name="name"
                       value="{{ old('name') }}"
                       maxlength="255"
                       autocomplete="off"
                       required>
            </label>

            <label>
                <span data-en="Email address"
                      data-zh="电子邮箱">
                    Email address
                </span>

                <input type="email"
                       name="email"
                       value="{{ old('email') }}"
                       maxlength="255"
                       autocomplete="off"
                       required>
            </label>

            <label>
                <span data-en="Account role"
                      data-zh="账号身份">
                    Account role
                </span>

                <select name="role" required>
                    @foreach($roles as $role)
                        <option value="{{ $role }}"
                            @selected(old('role') === $role)
                            data-en="{{ ucfirst($role) }}"
                            data-zh="{{ $role === 'coach' ? '教练' : '管理员' }}">
                            {{ ucfirst($role) }}
                        </option>
                    @endforeach
                </select>
            </label>

            <div class="staff-create-note">
                <strong data-en="Temporary password"
                        data-zh="临时密码">
                    Temporary password
                </strong>

                <p data-en="A secure password will be generated automatically. The new staff member must change it on first login."
                   data-zh="系统将自动生成安全密码，新员工首次登录时必须修改密码。">
                    A secure password will be generated automatically.
                    The new staff member must change it on first login.
                </p>
            </div>

            <button type="submit"
                    class="staff-create-submit"
                    data-en="Create account"
                    data-zh="创建账号">
                Create account
            </button>

            <a href="{{ route('admin.dashboard') }}"
               class="staff-create-cancel"
               data-en="Cancel"
               data-zh="取消">
                Cancel
            </a>

        </form>
    </div>
</section>

@endsection
