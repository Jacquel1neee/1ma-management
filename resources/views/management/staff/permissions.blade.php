@extends('layouts.management')

@section('title', 'Staff Permissions | 1MA Digital')

@section('content')

<section class="staff-page">

    <div class="staff-heading">
        <h1 data-en="Permission management"
            data-zh="权限管理">
            Permission management
        </h1>
        <p>{{ $staff->name }} — {{ $staff->email }}</p>
    </div>

    @if(session('permission_saved'))
        <div class="staff-create-note" role="status">
            <span data-en="Permission changes saved."
                  data-zh="权限修改已保存。">
                Permission changes saved.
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

        <form method="GET"
              action="{{ route('admin.staff.permissions', $staff) }}"
              class="staff-create-form">

            <label>
                <span data-en="Manage permissions for role"
                      data-zh="选择要管理的身份">
                    Manage permissions for role
                </span>

                <select name="role">
                    @foreach($roles as $availableRole)
                        <option value="{{ $availableRole->name }}"
                            @selected($role->id === $availableRole->id)>
                            {{ ucfirst($availableRole->name) }}
                        </option>
                    @endforeach
                </select>
            </label>

            <button type="submit"
                    class="staff-create-submit"
                    data-en="Select role"
                    data-zh="选择身份">
                Select role
            </button>

        </form>

        <div class="staff-create-note">
            <p data-en="Default permissions are inherited from the role. Custom permissions apply only to this account and selected role."
               data-zh="默认权限来自身份设定。自定义权限仅适用于此账号及所选身份。">
                Default permissions are inherited from the role.
                Custom permissions apply only to this account
                and selected role.
            </p>
        </div>

    </div>

    @if(config('organization.authorization_enabled', false))
        <div class="staff-create-note">
            <strong>
                {{ request()->attributes->get('organization')?->name }}
            </strong>

            <p data-en="Custom permissions apply only to the selected role in this organization."
               data-zh="自定义权限仅适用于当前道馆的指定角色。">
                Custom permissions apply only to the selected
                role in this organization.
            </p>
        </div>
    @endif

    <div class="permission-grid">

        @foreach($permissions as $module => $items)

            <section class="staff-create-panel permission-group">

                <h2>{{ ucfirst(str_replace('-', ' ', $module)) }}</h2>

                @foreach($items as $permission)

                    @php
                        $name = $permission->name;
                        $inherited = in_array($name, $defaults, true);
                        $granted = in_array($name, $custom, true);
                        $ability = $granted
                            ? 'staff-policy.revoke-permission'
                            : 'staff-policy.assign-permission';
                    @endphp

                    <div class="permission-row">

                        <div>
                            <strong>
                                {{ ucfirst(str_replace(['.', '-'], ' ', $name)) }}
                            </strong>

                            <small>
                                @if($inherited)
                                    <span data-en="Default access"
                                          data-zh="默认权限">
                                        Default access
                                    </span>
                                @elseif($granted)
                                    <span data-en="Custom access"
                                          data-zh="自定义权限">
                                        Custom access
                                    </span>
                                @else
                                    <span data-en="Not granted"
                                          data-zh="未授权">
                                        Not granted
                                    </span>
                                @endif
                            </small>
                        </div>

                        @if($inherited)
                            <span aria-label="Default permission">
                                <x-management.icon name="shield" />
                            </span>
                        @elseif(Gate::allows($ability, [$staff, $name, $role->name]))
                            <form method="POST"
                                  action="{{ route('admin.staff.permissions.update', $staff) }}">

                                @csrf
            <x-management.organization-context />
                                @method('PATCH')

                                <input type="hidden" name="role"
                                       value="{{ $role->name }}">

                                <input type="hidden" name="permission"
                                       value="{{ $name }}">

                                <input type="hidden" name="operation"
                                       value="{{ $granted ? 'revoke' : 'grant' }}">

                                <button type="submit"
                                        class="permission-toggle {{ $granted ? 'is-granted' : '' }}"
                                        data-en="{{ $granted ? 'Revoke' : 'Grant' }}"
                                        data-zh="{{ $granted ? '撤销' : '授权' }}">
                                    {{ $granted ? 'Revoke' : 'Grant' }}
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

            </section>

        @endforeach

    </div>

    <a href="{{ route('admin.staff.edit', $staff) }}"
       class="staff-create-cancel"
       data-en="Back to staff details"
       data-zh="返回员工详情">
        Back to staff details
    </a>

</section>

@endsection
