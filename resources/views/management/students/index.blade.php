@extends('layouts.management')

@section('title', 'Students | 1MA Digital')

@section('content')
<div class="academy-page">
    <div class="academy-heading">
        <div>
            <span class="academy-eyebrow">1MA / Sungai Long</span>
            <h1 data-en="Students" data-zh="学生管理">Students</h1>
            <p data-en="Manage student profiles and training records."
               data-zh="管理学生资料及训练记录。">
                Manage student profiles and training records.
            </p>
        </div>

        @can('students.create')
            <a class="academy-primary" href="{{ route('admin.students.create') }}">
                + <span data-en="Add Student" data-zh="新增学生">Add Student</span>
            </a>
        @endcan
    </div>

    @if(session('student_saved'))
        <div class="academy-success"
             data-en="Student record saved successfully."
             data-zh="学生资料已成功保存。">
            Student record saved successfully.
        </div>
    @endif

    <div class="academy-stats">
        @foreach([
            ['total', 'Total Students', '学生总数'],
            ['active', 'Active', '在籍'],
            ['paused', 'Paused', '暂停'],
            ['withdrawn', 'Withdrawn', '退学'],
        ] as [$key, $en, $zh])
            <div class="academy-panel">
                <span class="academy-muted" data-en="{{ $en }}" data-zh="{{ $zh }}">{{ $en }}</span>
                <strong class="academy-stat-value">{{ $statistics[$key] }}</strong>
            </div>
        @endforeach
    </div>

    <section class="academy-panel">
        <h2 data-en="Student Directory" data-zh="学生名单">Student Directory</h2>

        <form method="GET" class="academy-filters">
            <input name="search" maxlength="100"
                   value="{{ $filters['search'] ?? '' }}"
                   placeholder="Search name or student ID"
                   data-placeholder-en="Search name or student ID"
                   data-placeholder-zh="搜索姓名或学生编号">

            <select name="belt" aria-label="Belt rank">
                <option value="" data-en="All belts" data-zh="全部腰带">All belts</option>
                @foreach(config('academy.belts') as $key => $belt)
                    <option value="{{ $key }}"
                            @selected(($filters['belt'] ?? '') === $key)
                            data-en="{{ $belt['en'] }}" data-zh="{{ $belt['zh'] }}">
                        {{ $belt['en'] }}
                    </option>
                @endforeach
            </select>

            <select name="status" aria-label="Status">
                <option value="" data-en="All statuses" data-zh="全部状态">All statuses</option>
                @foreach(['active'=>'在籍','paused'=>'暂停','withdrawn'=>'退学'] as $key => $zh)
                    <option value="{{ $key }}"
                            @selected(($filters['status'] ?? '') === $key)
                            data-en="{{ ucfirst($key) }}" data-zh="{{ $zh }}">
                        {{ ucfirst($key) }}
                    </option>
                @endforeach
            </select>

            <button class="academy-primary" data-en="Search" data-zh="搜索">Search</button>
            <a class="academy-secondary" href="{{ route('admin.students.index') }}"
               data-en="Reset" data-zh="重置">Reset</a>
        </form>

        <div class="academy-list">
            @forelse($students as $student)
                <article class="academy-student-row">
                    <div class="academy-identity">
                        <div class="academy-avatar">{{ mb_substr($student->name, 0, 1) }}</div>
                        <div>
                            <strong>{{ $student->name }}</strong>
                            @if($student->chinese_name)
                                <div>{{ $student->chinese_name }}</div>
                            @endif
                            <small class="academy-muted">{{ $student->student_code }}</small>
                        </div>
                    </div>

                    @php($belt = config('academy.belts.'.$student->belt_rank))
                    <div class="academy-belt">
                        <span class="academy-belt-icon belt-{{ $student->belt_rank }}"></span>
                        <span data-en="{{ $belt['en'] ?? $student->belt_rank }}"
                              data-zh="{{ $belt['zh'] ?? $student->belt_rank }}">
                            {{ $belt['en'] ?? $student->belt_rank }}
                        </span>
                        @if($student->dan)
                            · {{ $student->dan }} Dan
                        @endif
                    </div>

                    <div class="academy-status status-{{ $student->status }}">
                        <span data-en="{{ ucfirst($student->status) }}"
                              data-zh="{{ ['active'=>'在籍','paused'=>'暂停','withdrawn'=>'退学'][$student->status] ?? $student->status }}">
                            {{ ucfirst($student->status) }}
                        </span>
                    </div>

                    @can('students.update')
                        <a class="academy-secondary"
                           href="{{ route('admin.students.edit', $student) }}"
                           data-en="Edit" data-zh="编辑">Edit</a>
                    @endcan
                </article>
            @empty
                <div class="academy-empty">
                    <h3 data-en="No students found" data-zh="暂无学生记录">No students found</h3>
                    <p data-en="Add your first student to get started."
                       data-zh="新增第一位学生，开始管理道馆。">
                        Add your first student to get started.
                    </p>
                </div>
            @endforelse
        </div>

        @if($students->hasPages())
            <div class="academy-pagination">
                @if($students->previousPageUrl())
                    <a class="academy-secondary" href="{{ $students->previousPageUrl() }}"
                       data-en="Previous" data-zh="上一页">Previous</a>
                @endif
                <span>{{ $students->currentPage() }} / {{ $students->lastPage() }}</span>
                @if($students->nextPageUrl())
                    <a class="academy-secondary" href="{{ $students->nextPageUrl() }}"
                       data-en="Next" data-zh="下一页">Next</a>
                @endif
            </div>
        @endif
    </section>
</div>
@endsection
