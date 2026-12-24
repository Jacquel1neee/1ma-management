@extends('layouts.management')

@section('title', 'Staff Details | 1MA Digital')

@section('content')

<section class="staff-page">

    <div class="staff-heading">
        <h1>{{ $staff->name }}</h1>

        <p data-en="Manage staff account details and status."
           data-zh="管理员工账号资料及状态。">
            Manage staff account details and status.
        </p>
    </div>

    @if(session('staff_saved'))
        <div class="staff-create-note" role="status">
            <span data-en="Changes saved successfully."
                  data-zh="修改已成功保存。">
                Changes saved successfully.
            </span>
        </div>
    @endif

    @if($errors->any())
        <div class="staff-create-error" role="alert">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <div class="staff-create-panel staff-create-form">

        <label>
            <span data-en="Email address"
                  data-zh="电子邮箱">
                Email address
            </span>
            <strong>{{ $staff->email }}</strong>
        </label>

        <label>
            <span data-en="Assigned roles"
                  data-zh="已分配身份">
                Assigned roles
            </span>
            <strong>
                {{ $staff->getRoleNames()->map(fn ($role) => ucfirst($role))->implode(' / ') }}
            </strong>
        </label>

        <label>
            <span data-en="Account status"
                  data-zh="账号状态">
                Account status
            </span>

            @if($staff->is_active)
                <strong data-en="Active" data-zh="正常">
                    Active
                </strong>
            @else
                <strong data-en="Inactive" data-zh="已停用">
                    Inactive
                </strong>
            @endif
        </label>

        @can('staff-policy.update', $staff)
            <form method="POST"
                  action="{{ route('admin.staff.update', $staff) }}"
                  class="staff-create-form">

                @csrf
                @method('PATCH')

                <label>
                    <span data-en="Full name"
                          data-zh="姓名">
                        Full name
                    </span>

                    <input type="text"
                           name="name"
                           value="{{ old('name', $staff->name) }}"
                           maxlength="255"
                           required>
                </label>

                <button type="submit"
                        class="staff-create-submit"
                        data-en="Save changes"
                        data-zh="保存修改">
                    Save changes
                </button>
            </form>
        @else
            <label>
                <span data-en="Full name" data-zh="姓名">
                    Full name
                </span>
                <strong>{{ $staff->name }}</strong>
            </label>
        @endcan

    </div>

    @can('staff-policy.change-status', [$staff, ! $staff->is_active])

        <div class="staff-create-panel staff-create-form">

            <h2 data-en="Account access"
                data-zh="账号访问权限">
                Account access
            </h2>

            <form method="POST"
                  action="{{ route('admin.staff.status', $staff) }}"
                  class="staff-create-form">

                @csrf
                @method('PATCH')

                <input type="hidden"
                       name="active"
                       value="{{ $staff->is_active ? '0' : '1' }}">

                @if($staff->is_active)

                    <p data-en="Deactivation prevents login and revokes existing sessions. Historical records will be preserved."
                       data-zh="停用后将禁止登录并撤销现有会话，历史记录将保留。">
                        Deactivation prevents login and revokes
                        existing sessions. Historical records
                        will be preserved.
                    </p>

                    <label>
                        <span data-en="Reason for deactivation"
                              data-zh="停用原因">
                            Reason for deactivation
                        </span>

                        <input type="text"
                               name="reason"
                               maxlength="500"
                               required>
                    </label>

                    <label style="display:flex;align-items:center">
                        <input type="checkbox"
                               style="width:18px;min-height:18px"
                               required>

                        <span data-en="I confirm this account should be deactivated."
                              data-zh="我确认停用此账号。">
                            I confirm this account should be deactivated.
                        </span>
                    </label>

                    <button type="submit"
                            class="staff-create-submit"
                            data-en="Deactivate account"
                            data-zh="停用账号">
                        Deactivate account
                    </button>

                @else

                    <button type="submit"
                            class="staff-create-submit"
                            data-en="Reactivate account"
                            data-zh="重新启用账号">
                        Reactivate account
                    </button>

                @endif

            </form>

        </div>

    @endcan

    <x-management.staff-roles :staff="$staff" />

    <x-management.staff-password :staff="$staff" />

    @can('staff-policy.view-permissions', $staff)
        <div class="staff-create-panel staff-create-form">
            <h2 data-en="Custom permissions"
                data-zh="自定义权限">
                Custom permissions
            </h2>

            <a href="{{ route('admin.staff.permissions', $staff) }}"
               class="staff-create-submit"
               data-en="Manage permissions"
               data-zh="管理权限">
                Manage permissions
            </a>
        </div>
    @endcan

    <a href="{{ route('admin.staff.index') }}"
       class="staff-create-cancel"
       data-en="Back to staff directory"
       data-zh="返回员工列表">
        Back to staff directory
    </a>

</section>

@endsection
