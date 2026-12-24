@extends('layouts.management')

@section('title', 'Staff Details | 1MA Digital')

@section('content')

<section class="staff-page">

    <div class="staff-heading">
        <h1>{{ $staff->name }}</h1>

        <p data-en="Manage staff access in the current organization."
           data-zh="管理当前道馆的员工访问权限。">
            Manage staff access in the current organization.
        </p>

        <strong>
            {{ request()->attributes->get('organization')?->name }}
        </strong>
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

        <h2 data-en="Account information"
            data-zh="账号资料">
            Account information
        </h2>

        <label>
            <span data-en="Full name" data-zh="姓名">
                Full name
            </span>
            <strong>{{ $staff->name }}</strong>
        </label>

        <label>
            <span data-en="Email address" data-zh="电子邮箱">
                Email address
            </span>
            <strong>{{ $staff->email }}</strong>
        </label>

        <label>
            <span data-en="Global account status"
                  data-zh="全局账号状态">
                Global account status
            </span>

            <strong data-en="{{ $staff->is_active ? 'Active' : 'Inactive' }}"
                    data-zh="{{ $staff->is_active ? '正常' : '已停用' }}">
                {{ $staff->is_active ? 'Active' : 'Inactive' }}
            </strong>
        </label>

        <div class="staff-create-note">
            <p data-en="Account name, email and password are shared across organizations and cannot be changed here."
               data-zh="姓名、邮箱及密码属于全局账号资料，不能在此修改。">
                Account name, email and password are shared
                across organizations and cannot be changed here.
            </p>
        </div>

    </div>

    <div class="staff-create-panel staff-create-form">

        <h2 data-en="Organization membership"
            data-zh="道馆员工身份">
            Organization membership
        </h2>

        <label>
            <span data-en="Membership status"
                  data-zh="道馆身份状态">
                Membership status
            </span>

            <strong data-en="{{ $membership->is_active ? 'Active' : 'Inactive' }}"
                    data-zh="{{ $membership->is_active ? '正常' : '已停用' }}">
                {{ $membership->is_active ? 'Active' : 'Inactive' }}
            </strong>
        </label>

        <label>
            <span data-en="Organization roles"
                  data-zh="当前道馆角色">
                Organization roles
            </span>

            <div class="staff-role-list">
                @foreach($roles as $role)
                    <span class="staff-role-tag staff-role-{{ $role->name }}"
                          data-en="{{ ucfirst($role->name) }}"
                          data-zh="{{ [
                              'developer' => '开发者',
                              'owner' => '负责人',
                              'admin' => '管理员',
                              'coach' => '教练',
                          ][$role->name] ?? $role->name }}">
                        {{ ucfirst($role->name) }}
                    </span>
                @endforeach
            </div>
        </label>

        @if($membership->is_active || $staff->is_active)
            @can('staff-policy.change-status', [$staff, ! $membership->is_active])

                <form method="POST"
                      action="{{ route('admin.staff.status', $staff) }}"
                      class="staff-create-form">

                    @csrf
                    @method('PATCH')

                    <x-management.organization-context />

                    <input type="hidden"
                           name="active"
                           value="{{ $membership->is_active ? '0' : '1' }}">

                    @if($membership->is_active)

                        <div class="staff-create-note">
                            <p data-en="Deactivation only removes access to this organization. Other organizations and historical records are unaffected."
                               data-zh="停用仅影响当前道馆的访问权限，不影响其他道馆及历史记录。">
                                Deactivation only removes access
                                to this organization. Other organizations
                                and historical records are unaffected.
                            </p>
                        </div>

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

                            <span data-en="Confirm membership deactivation"
                                  data-zh="确认停用当前道馆身份">
                                Confirm membership deactivation
                            </span>
                        </label>

                    @endif

                    <button type="submit"
                            class="staff-create-submit"
                            data-en="{{ $membership->is_active ? 'Deactivate membership' : 'Reactivate membership' }}"
                            data-zh="{{ $membership->is_active ? '停用道馆身份' : '恢复道馆身份' }}">
                        {{ $membership->is_active ? 'Deactivate membership' : 'Reactivate membership' }}
                    </button>

                </form>

            @endcan
        @endif

    </div>

    @if(app(\App\Services\ActiveRoleAuthorization::class)->isManagement(auth()->user()))

        @can('staff-policy.update', $staff)

            <div class="staff-create-panel staff-create-form">

                <h2 data-en="Organization role management"
                    data-zh="道馆角色管理">
                    Organization role management
                </h2>

                @foreach(['admin', 'coach'] as $roleName)

                    @php
                        $assigned = $roles->contains('name', $roleName);
                        $canRemove = $roles->count() > 1;
                    @endphp

                    <div class="permission-row">

                        <strong data-en="{{ ucfirst($roleName) }}"
                                data-zh="{{ $roleName === 'admin' ? '管理员' : '教练' }}">
                            {{ ucfirst($roleName) }}
                        </strong>

                        @if(Gate::allows('staff-policy.create', $roleName) && (!$assigned || $canRemove))

                            <form method="POST"
                                  action="{{ route('admin.staff.roles.update', $staff) }}">

                                @csrf
                                @method('PATCH')

                                <x-management.organization-context />

                                <input type="hidden"
                                       name="role"
                                       value="{{ $roleName }}">

                                <input type="hidden"
                                       name="operation"
                                       value="{{ $assigned ? 'remove' : 'assign' }}">

                                <button type="submit"
                                        class="permission-toggle {{ $assigned ? 'is-granted' : '' }}"
                                        data-en="{{ $assigned ? 'Remove' : 'Assign' }}"
                                        data-zh="{{ $assigned ? '移除' : '分配' }}">
                                    {{ $assigned ? 'Remove' : 'Assign' }}
                                </button>

                            </form>

                        @else

                            <span data-en="Restricted"
                                  data-zh="受限制">
                                Restricted
                            </span>

                        @endif

                    </div>

                @endforeach

                <p data-en="At least one staff role must remain."
                   data-zh="必须保留至少一个员工角色。">
                    At least one staff role must remain.
                </p>

            </div>

        @endcan

    @endif

    @can('staff-policy.view-permissions', $staff)

        <div class="staff-create-panel staff-create-form">

            <h2 data-en="Organization permissions"
                data-zh="道馆访问权限">
                Organization permissions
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
