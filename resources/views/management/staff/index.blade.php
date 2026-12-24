@extends('layouts.management')

@section('title', 'Staff & Access | 1MA Digital')

@section('content')

<div class="staff-page">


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

    <section class="staff-heading">

        <p class="staff-breadcrumb">
            <a href="{{ route('admin.dashboard') }}"
               data-en="Management"
               data-zh="管理工作台">
                Management
            </a>

            <span>/</span>

            <span data-en="Staff & Access"
                  data-zh="员工与权限">
                Staff & Access
            </span>
        </p>

        <h1 data-en="Staff & Access"
            data-zh="员工与权限">
            Staff & Access
        </h1>

        <p class="staff-description"
           data-en="Manage staff accounts, roles and access permissions."
           data-zh="管理员工账号、角色及访问权限。">
            Manage staff accounts, roles and access permissions.
        </p>

    </section>

    <section class="staff-stat-grid">

        @foreach([
            ['total', 'Total Staff', '员工总数', 'users'],
            ['active', 'Active Accounts', '有效账号', 'coach'],
            ['inactive', 'Inactive Accounts', '停用账号', 'users'],
            ['custom_access', 'Custom Access', '自定义权限', 'shield'],
        ] as [$key, $label, $zh, $icon])

            <article class="staff-stat-card">

                <div class="staff-stat-top">

                    <span data-en="{{ $label }}"
                          data-zh="{{ $zh }}">
                        {{ $label }}
                    </span>

                    <div class="staff-stat-icon">
                        <x-management.icon :name="$icon" />
                    </div>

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

                <p data-en="View and search staff accounts."
                   data-zh="查看及搜索员工账号。">
                    View and search staff accounts.
                </p>

            </div>

        </div>

        <form method="GET"
              action="{{ route('admin.staff.index') }}"
              class="staff-filter-form">

            <div class="staff-filter-field staff-search">

                <label for="staff-search"
                       data-en="Search"
                       data-zh="搜索">
                    Search
                </label>

                <input type="search"
                       id="staff-search"
                       name="search"
                       value="{{ $search }}"
                       maxlength="100"
                       placeholder="Name or email"
                       data-placeholder-en="Name or email"
                       data-placeholder-zh="姓名或邮箱">

            </div>

            <div class="staff-filter-field">

                <label for="staff-role"
                       data-en="Role"
                       data-zh="角色">
                    Role
                </label>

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
                                ][$availableRole] }}">

                            {{ ucfirst($availableRole) }}

                        </option>

                    @endforeach

                </select>

            </div>

            <div class="staff-filter-field">

                <label for="staff-status"
                       data-en="Status"
                       data-zh="账号状态">
                    Status
                </label>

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
                ['Last Login', '最后登录'],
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

                            <strong><a href="{{ route('admin.staff.edit', $member) }}"
       class="staff-detail-link">
        {{ $member->name }}
    </a></strong>

                            <span>{{ $member->email }}</span>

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
                              data-zh="角色">
                            Roles
                        </span>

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
                              data-zh="状态">
                            Status
                        </span>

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
                              data-en="Last Login"
                              data-zh="最后登录">
                            Last Login
                        </span>

                        @if($member->last_login_at)

                            <div class="staff-login-date">

                                <span>
                                    {{ $member->last_login_at->format('d M Y') }}
                                </span>

                                <small>
                                    {{ $member->last_login_at->format('h:i A') }}
                                </small>

                            </div>

                        @else

                            <span class="staff-muted"
                                  data-en="Not recorded"
                                  data-zh="暂无记录">
                                Not recorded
                            </span>

                        @endif

                    </div>

                    <div class="staff-cell">

                        <span class="staff-mobile-label"
                              data-en="Protection"
                              data-zh="账号保护">
                            Protection
                        </span>

                        @if($member->hasAnyRole(['developer', 'owner']))

                            <span class="staff-protection">

                                <x-management.icon name="shield" />

                                <span data-en="Protected"
                                      data-zh="受保护">
                                    Protected
                                </span>

                            </span>

                        @else

                            <span class="staff-muted"
                                  data-en="Standard"
                                  data-zh="普通账号">
                                Standard
                            </span>

                        @endif

                    </div>

                </article>

            @empty

                <div class="staff-empty">

                    <div class="empty-state-icon">
                        <x-management.icon name="users" />
                    </div>

                    <strong data-en="No matching staff accounts"
                            data-zh="没有符合条件的员工">
                        No matching staff accounts
                    </strong>

                    <p data-en="Try another search or reset your filters."
                       data-zh="请尝试其他关键词或重置筛选条件。">
                        Try another search or reset your filters.
                    </p>

                    <a href="{{ route('admin.staff.index') }}"
                       class="staff-button staff-button-secondary"
                       data-en="Reset Filters"
                       data-zh="重置筛选">
                        Reset Filters
                    </a>

                </div>

            @endforelse

        </div>

        <div class="staff-directory-footer">

            <div class="staff-result-count">

                <span data-en="Results"
                      data-zh="搜索结果">
                    Results
                </span>

                {{ $staff->firstItem() ?? 0 }}
                –
                {{ $staff->lastItem() ?? 0 }}

                <span data-en="of" data-zh="共">of</span>

                {{ $staff->total() }}

            </div>

            @if($staff->hasPages())

                <nav class="staff-pagination"
                     aria-label="Pagination">

                    @if($staff->onFirstPage())

                        <span class="staff-button staff-button-secondary staff-disabled"
                              data-en="Previous"
                              data-zh="上一页">
                            Previous
                        </span>

                    @else

                        <a href="{{ $staff->previousPageUrl() }}"
                           class="staff-button staff-button-secondary"
                           data-en="Previous"
                           data-zh="上一页">
                            Previous
                        </a>

                    @endif

                    <span>
                        {{ $staff->currentPage() }}
                        /
                        {{ $staff->lastPage() }}
                    </span>

                    @if($staff->hasMorePages())

                        <a href="{{ $staff->nextPageUrl() }}"
                           class="staff-button staff-button-secondary"
                           data-en="Next"
                           data-zh="下一页">
                            Next
                        </a>

                    @else

                        <span class="staff-button staff-button-secondary staff-disabled"
                              data-en="Next"
                              data-zh="下一页">
                            Next
                        </span>

                    @endif

                </nav>

            @endif

        </div>

    </section>

</div>

@endsection
