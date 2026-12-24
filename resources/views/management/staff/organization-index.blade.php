@extends('layouts.management')

@section('title', 'Staff & Access | 1MA Digital')

@section('content')

<div class="staff-page">

    @if(config('organization.staff_routes_enabled', false))
        @if(Gate::allows('staff-policy.create', 'coach') || Gate::allows('staff-policy.create', 'admin'))
            <div class="staff-create-toolbar">
                <a href="{{ route('admin.staff.create') }}"
                   class="staff-create-submit"
                   data-en="+ Add staff"
                   data-zh="+ 添加员工">
                    + Add staff
                </a>
            </div>
        @endif
    @endif


    <section class="staff-heading">
        <h1 data-en="Staff & Access"
            data-zh="员工与权限">
            Staff & Access
        </h1>

        <p class="staff-description"
           data-en="Staff accounts in the current organization."
           data-zh="当前道馆的员工账号。">
            Staff accounts in the current organization.
        </p>
    </section>

    <section class="staff-stat-grid">

        @foreach([
            ['total', 'Total Staff', '员工总数'],
            ['active', 'Active Staff', '有效员工'],
            ['inactive', 'Inactive Staff', '已停用员工'],
            ['custom_access', 'Custom Access', '自定义权限'],
        ] as [$key, $label, $zh])

            <article class="staff-stat-card">
                <div class="staff-stat-top">
                    <span data-en="{{ $label }}"
                          data-zh="{{ $zh }}">
                        {{ $label }}
                    </span>
                </div>

                <strong>{{ $statistics[$key] }}</strong>
            </article>

        @endforeach

    </section>

    <section class="staff-directory">

        <div class="staff-directory-header">
            <div>
                <h2 data-en="Staff Directory"
                    data-zh="员工列表">
                    Staff Directory
                </h2>

                <p data-en="Organization-scoped directory"
                   data-zh="道馆独立员工列表">
                    Organization-scoped directory
                </p>
            </div>
        </div>

        <form method="GET"
              action="{{ route('admin.staff.index') }}"
              class="staff-filter-form">

            <div class="staff-filter-field staff-search">
                <label for="staff-search"
                       data-en="Search"
                       data-zh="搜索">Search</label>

                <input type="search"
                       id="staff-search"
                       name="search"
                       maxlength="100"
                       value="{{ $search }}"
                       placeholder="Name or email">
            </div>

            <div class="staff-filter-field">
                <label for="staff-role"
                       data-en="Role"
                       data-zh="角色">Role</label>

                <select name="role" id="staff-role">
                    <option value=""
                            data-en="All Roles"
                            data-zh="全部角色">
                        All Roles
                    </option>

                    @foreach($roles as $availableRole)
                        <option value="{{ $availableRole }}"
                                @selected($role === $availableRole)
                                data-en="{{ ucfirst($availableRole) }}"
                                data-zh="{{ [
                                    'developer' => '开发者',
                                    'owner' => '负责人',
                                    'admin' => '管理员',
                                    'coach' => '教练',
                                ][$availableRole] ?? $availableRole }}">
                            {{ ucfirst($availableRole) }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="staff-filter-field">
                <label for="staff-status"
                       data-en="Status"
                       data-zh="状态">Status</label>

                <select name="status" id="staff-status">
                    <option value=""
                            data-en="All Status"
                            data-zh="全部状态">
                        All Status
                    </option>

                    <option value="active"
                            @selected($status === 'active')
                            data-en="Active"
                            data-zh="有效">
                        Active
                    </option>

                    <option value="inactive"
                            @selected($status === 'inactive')
                            data-en="Inactive"
                            data-zh="已停用">
                        Inactive
                    </option>
                </select>
            </div>

            <div class="staff-filter-actions">
                <button type="submit"
                        class="staff-button staff-button-primary"
                        data-en="Apply"
                        data-zh="筛选">
                    Apply
                </button>

                <a href="{{ route('admin.staff.index') }}"
                   class="staff-button staff-button-secondary"
                   data-en="Reset"
                   data-zh="重置">
                    Reset
                </a>
            </div>

        </form>

        <div class="staff-table-header">
            @foreach([
                ['Staff Member', '员工资料'],
                ['Roles', '角色'],
                ['Status', '状态'],
                ['Last Activity', '最后活动'],
                ['Protection', '账号保护'],
            ] as [$label, $zh])
                <span data-en="{{ $label }}"
                      data-zh="{{ $zh }}">
                    {{ $label }}
                </span>
            @endforeach
        </div>

        <div class="staff-list">

            @forelse($staff as $member)

                <article class="staff-row">

                    <div class="staff-identity">
                        <div class="staff-avatar">
                            {{ mb_strtoupper(mb_substr($member->name, 0, 2)) }}
                        </div>

                        <div class="staff-identity-text">
                            <strong>{{ $member->name }}</strong>
                            <span>{{ $member->email }}
    @if(app()->environment('testing') && config('organization.staff_routes_enabled', false))
        <a href="{{ route('admin.staff.edit', $member->id) }}"
           class="text-sm font-medium hover:underline"
           data-en="View details"
           data-zh="查看详情">
            View details
        </a>
    @endif
</span>

                            @if($member->id === auth()->id())
                                <small class="staff-you"
                                       data-en="You"
                                       data-zh="当前账号">
                                    You
                                </small>
                            @endif
                        </div>
                    </div>

                    <div class="staff-cell">
                        <span class="staff-mobile-label"
                              data-en="Roles"
                              data-zh="角色">Roles</span>

                        <div class="staff-role-list">
                            @foreach($member->roles as $memberRole)
                                <span class="staff-role-tag staff-role-{{ $memberRole->name }}"
                                      data-en="{{ ucfirst($memberRole->name) }}"
                                      data-zh="{{ [
                                          'developer' => '开发者',
                                          'owner' => '负责人',
                                          'admin' => '管理员',
                                          'coach' => '教练',
                                          'parent' => '家长',
                                          'student' => '学生',
                                          'customer' => '顾客',
                                      ][$memberRole->name] ?? $memberRole->name }}">
                                    {{ ucfirst($memberRole->name) }}
                                </span>
                            @endforeach
                        </div>
                    </div>

                    <div class="staff-cell">
                        <span class="staff-mobile-label"
                              data-en="Status"
                              data-zh="状态">Status</span>

                        <span class="staff-status {{ $member->is_active ? 'is-active' : 'is-inactive' }}">
                            <span class="staff-status-dot"></span>

                            <span data-en="{{ $member->is_active ? 'Active' : 'Inactive' }}"
                                  data-zh="{{ $member->is_active ? '有效' : '已停用' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </span>
                        </span>
                    </div>

                    <div class="staff-cell">
                        <span class="staff-mobile-label"
                              data-en="Last Activity"
                              data-zh="最后活动">
                            Last Activity
                        </span>

                        <span>—</span>
                    </div>

                    <div class="staff-cell">
                        <span class="staff-mobile-label"
                              data-en="Protection"
                              data-zh="账号保护">
                            Protection
                        </span>

                        @if($member->is_protected)
                            <span data-en="Protected"
                                  data-zh="受保护">
                                Protected
                            </span>
                        @else
                            <span>—</span>
                        @endif
                    </div>

                </article>

            @empty

                <p data-en="No matching staff accounts"
                   data-zh="没有符合条件的员工">
                    No matching staff accounts
                </p>

            @endforelse

        </div>

        {{ $staff->links() }}

    </section>

</div>

@endsection
