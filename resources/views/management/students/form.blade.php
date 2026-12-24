@extends('layouts.management')

@section('title', 'Student Profile | 1MA Digital')

@section('content')
<div class="academy-page">
    <div class="academy-heading">
        <div>
            <a href="{{ route('admin.students.index') }}"
               class="academy-muted"
               data-en="← Students" data-zh="← 学生管理">← Students</a>

            <h1 data-en="{{ $student->exists ? 'Edit Student' : 'Add Student' }}"
                data-zh="{{ $student->exists ? '编辑学生' : '新增学生' }}">
                {{ $student->exists ? 'Edit Student' : 'Add Student' }}
            </h1>
        </div>
    </div>

    @if($errors->any())
        <div class="academy-errors" role="alert">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <section class="academy-panel">
        <h2 data-en="Personal Information" data-zh="个人资料">Personal Information</h2>

        <form method="POST"
              action="{{ $student->exists ? route('admin.students.update', $student) : route('admin.students.store') }}">
            @csrf
            <x-management.organization-context />
            @if($student->exists)
                @method('PATCH')
            @endif

            <div class="academy-form-grid">
                @foreach([
                    ['name','Full Name','姓名','text',true],
                    ['chinese_name','Chinese Name','中文姓名','text',false],
                    ['date_of_birth','Date of Birth','出生日期','date',false],
                    ['phone','Phone','电话号码','tel',false],
                    ['email','Email','电子邮箱','email',false],
                    ['joined_at','Joining Date','入学日期','date',true],
                ] as [$field,$en,$zh,$type,$required])
                    <label class="academy-field">
                        <span>
                            <span data-en="{{ $en }}" data-zh="{{ $zh }}">{{ $en }}</span>
                            @if($required) * @endif
                        </span>
                        <input type="{{ $type }}" name="{{ $field }}"
                               value="{{ old($field, $type === 'date' ? ($student->{$field}?->toDateString() ?? ($field === 'joined_at' ? now()->toDateString() : '')) : $student->{$field}) }}"
                               @if($required) required @endif
                               @if($type === 'date') max="{{ now()->toDateString() }}" @endif>
                    </label>
                @endforeach

                <label class="academy-field">
                    <span data-en="Gender" data-zh="性别">Gender</span>
                    <select name="gender">
                        <option value="" data-en="Not specified" data-zh="未填写">Not specified</option>
                        @foreach(['male'=>'男','female'=>'女','other'=>'其他'] as $key=>$zh)
                            <option value="{{ $key }}" @selected(old('gender',$student->gender)===$key)
                                    data-en="{{ ucfirst($key) }}" data-zh="{{ $zh }}">
                                {{ ucfirst($key) }}
                            </option>
                        @endforeach
                    </select>
                </label>

                <label class="academy-field">
                    <span data-en="Belt Rank" data-zh="腰带等级">Belt Rank</span>
                    <select name="belt_rank" id="student-belt" required>
                        @foreach(config('academy.belts') as $key=>$belt)
                            <option value="{{ $key }}"
                                    @selected(old('belt_rank',$student->belt_rank ?? 'white')===$key)
                                    data-en="{{ $belt['en'] }}" data-zh="{{ $belt['zh'] }}">
                                {{ $belt['en'] }}
                            </option>
                        @endforeach
                    </select>
                </label>

                <label class="academy-field" id="student-dan-field">
                    <span data-en="Black Belt Dan" data-zh="黑带段位">Black Belt Dan</span>
                    <input type="number" name="dan" id="student-dan"
                           min="1" max="10" value="{{ old('dan',$student->dan) }}">
                </label>
            </div>

            <div class="academy-actions">
                <button class="academy-primary" type="submit"
                        data-en="Save Student" data-zh="保存学生">Save Student</button>
                <a class="academy-secondary" href="{{ route('admin.students.index') }}"
                   data-en="Cancel" data-zh="取消">Cancel</a>
            </div>
        </form>
    </section>

    @if($student->exists)

        @can('students.view')
            @php
                $canManageFamily = app(\App\Services\ActiveRoleAuthorization::class)
                    ->isManagement(auth()->user())
                    && auth()->user()->can('students.update');
            @endphp
            <section class="academy-panel">
                <h2 data-en="Family & Guardians"
                    data-zh="家庭与监护人">Family & Guardians</h2>

                <p class="academy-muted">
                    {{ $student->guardians()->count() }}
                    <span data-en="linked guardians"
                          data-zh="位已绑定监护人">linked guardians</span>
                </p>

                <div class="academy-actions">
                    <a class="academy-primary"
                       href="{{ route('admin.students.family.index', $student) }}"
                       data-en="{{ $canManageFamily ? 'Manage Family' : 'View Family & Contacts' }}"
                       data-zh="{{ $canManageFamily ? '管理家庭' : '查看家庭与联系人' }}">
                        {{ $canManageFamily ? 'Manage Family' : 'View Family & Contacts' }}
                    </a>
                </div>
            </section>
        @endcan

        @can('students.archive')
            <section class="academy-panel">
                <h2 data-en="Enrollment Status" data-zh="学籍状态">Enrollment Status</h2>
                <p class="academy-muted"
                   data-en="Changing status preserves historical records."
                   data-zh="修改学籍状态不会删除历史记录。">
                    Changing status preserves historical records.
                </p>

                <form method="POST" action="{{ route('admin.students.status',$student) }}">
                    @csrf
            <x-management.organization-context />
                    @method('PATCH')
                    <div class="academy-actions">
                        <select name="status" aria-label="Enrollment status">
                            @foreach(['active'=>'在籍','paused'=>'暂停','withdrawn'=>'退学'] as $key=>$zh)
                                <option value="{{ $key }}" @selected($student->status===$key)
                                        data-en="{{ ucfirst($key) }}" data-zh="{{ $zh }}">
                                    {{ ucfirst($key) }}
                                </option>
                            @endforeach
                        </select>

                        <button class="academy-secondary"
                                data-en="Update Status" data-zh="更新状态">Update Status</button>
                    </div>
                </form>
            </section>
        @endcan
    @endif
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const belt = document.getElementById('student-belt');
    const dan = document.getElementById('student-dan');
    const field = document.getElementById('student-dan-field');

    const sync = () => {
        const black = belt.value === 'black';
        field.hidden = !black;
        dan.disabled = !black;
        if (!black) dan.value = '';
    };

    belt.addEventListener('change', sync);
    sync();
});
</script>
@endsection
