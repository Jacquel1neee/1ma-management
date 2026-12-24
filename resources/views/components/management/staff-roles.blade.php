@props(['staff'])

@if(
    app(\App\Services\ActiveRoleAuthorization::class)
        ->isManagement(auth()->user())
    && Gate::allows('staff-policy.update', $staff)
)

<div class="staff-create-panel staff-create-form">

    <h2 data-en="Manage roles"
        data-zh="身份管理">
        Manage roles
    </h2>

    <div class="staff-create-note">
        <p data-en="One account can have multiple roles. Permissions are isolated by the active role."
           data-zh="同一个账号可以拥有多个身份，权限根据当前身份独立生效。">
            One account can have multiple roles.
            Permissions are isolated by the active role.
        </p>
    </div>

    @foreach(['admin', 'coach'] as $role)

        @php
            $assigned = $staff->hasRole($role);
            $staffRoleCount = $staff->getRoleNames()
                ->intersect(config('active-role.staff_roles'))
                ->count();
        @endphp

        <div class="permission-row">

            <div>
                <strong
                    data-en="{{ ucfirst($role) }}"
                    data-zh="{{ $role === 'admin' ? '管理员' : '教练' }}">
                    {{ ucfirst($role) }}
                </strong>

                <small
                    data-en="{{ $assigned ? 'Assigned' : 'Not assigned' }}"
                    data-zh="{{ $assigned ? '已分配' : '未分配' }}">
                    {{ $assigned ? 'Assigned' : 'Not assigned' }}
                </small>
            </div>

            @if(
                Gate::allows('staff-policy.create', $role)
                && (!$assigned || $staffRoleCount > 1)
            )

                <form method="POST"
                      action="{{ route('admin.staff.roles.update', $staff) }}">

                    @csrf
                    @method('PATCH')

                    <input type="hidden"
                           name="role"
                           value="{{ $role }}">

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

                <span data-en="Protected"
                      data-zh="受保护">
                    Protected
                </span>

            @endif

        </div>

    @endforeach

    <p data-en="Changing roles signs the staff member out of existing database sessions. Removing a role also removes its custom permissions."
       data-zh="修改身份将撤销员工现有数据库会话。移除身份时也会移除该身份的自定义权限。">
        Changing roles signs the staff member out of existing
        database sessions. Removing a role also removes
        its custom permissions.
    </p>

</div>

@endif
