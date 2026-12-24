@extends('layouts.management')

@section('title', 'Family Management | 1MA Digital')

@section('content')
<div class="academy-page">
    <div class="academy-heading">
        <div>
            <a class="academy-muted"
               href="{{ route('admin.students.edit', $student) }}"
               data-en="← Student Profile"
               data-zh="← 学生档案">← Student Profile</a>

            <h1 data-en="{{ $canManage ? 'Family Management' : 'Family & Contacts' }}"
                data-zh="{{ $canManage ? '家庭管理' : '家庭与联系人' }}">
                {{ $canManage ? 'Family Management' : 'Family & Contacts' }}
            </h1>

            <p>{{ $student->name }} · {{ $student->student_code }}</p>
        </div>
    </div>

    @unless($canManage)
        <section class="academy-panel family-readonly">
            <strong data-en="Read-only Access"
                    data-zh="只读权限">Read-only Access</strong>
            <p class="academy-muted"
               data-en="Contact details are available for student care and emergencies."
               data-zh="联系人资料仅供学生照护及紧急联络使用。">
                Contact details are available for student care and emergencies.
            </p>
        </section>
    @endunless

    @if(session('family_saved'))
        <section class="academy-panel">
            <span data-en="Changes saved successfully."
                  data-zh="资料已成功保存。">Changes saved successfully.</span>
        </section>
    @endif

    @if($errors->any())
        <div class="academy-errors" role="alert">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <section class="academy-panel">
        <h2 data-en="Linked Guardians"
            data-zh="已绑定监护人">Linked Guardians</h2>

        @forelse($student->guardians as $guardian)
            <article class="family-card">
                <h3>{{ $guardian->name }}</h3>

                @if($guardian->chinese_name)
                    <p>{{ $guardian->chinese_name }}</p>
                @endif

                <p class="academy-muted">{{ $guardian->phone }}</p>

                @if($guardian->email)
                    <p class="academy-muted">{{ $guardian->email }}</p>
                @endif

                <p class="academy-muted">
                    @if($guardian->pivot->portal_access_enabled)
                        <span data-en="Portal enabled"
                              data-zh="已启用家长平台">Portal enabled</span>
                    @else
                        <span data-en="Portal disabled"
                              data-zh="家长平台未启用">Portal disabled</span>
                    @endif
                </p>

                <div class="family-contact-details">
                    <p>
                        <strong data-en="Relationship"
                                data-zh="关系">Relationship</strong>:
                        <span data-en="{{ ucfirst($guardian->pivot->relationship) }}"
                              data-zh="{{ [
                                'father'=>'父亲',
                                'mother'=>'母亲',
                                'grandfather'=>'祖父／外祖父',
                                'grandmother'=>'祖母／外祖母',
                                'guardian'=>'监护人',
                                'other'=>'其他',
                              ][$guardian->pivot->relationship] ?? '其他' }}">
                            {{ ucfirst($guardian->pivot->relationship) }}
                        </span>
                    </p>

                    @if($guardian->pivot->is_primary_contact)
                        <span class="family-contact-badge"
                              data-en="Primary Contact"
                              data-zh="主要联系人">Primary Contact</span>
                    @endif

                    @if($guardian->pivot->is_emergency_contact)
                        <span class="family-contact-badge emergency"
                              data-en="Emergency Contact"
                              data-zh="紧急联系人">Emergency Contact</span>
                    @endif
                </div>

                @php
                    $rawPhone = trim($guardian->phone);
                    $digits = preg_replace('/[^0-9]/', '', $rawPhone);

                    $international = str_starts_with($rawPhone, '+')
                        ? $digits
                        : (str_starts_with($digits, '00')
                            ? substr($digits, 2)
                            : (str_starts_with($digits, '0')
                                ? '60'.substr($digits, 1)
                                : $digits));

                    $validPhone = preg_match('/^[1-9][0-9]{7,14}$/', $international)
                        && (
                            str_starts_with($rawPhone, '+')
                            || str_starts_with($digits, '00')
                            || str_starts_with($digits, '0')
                            || str_starts_with($digits, '60')
                        );
                @endphp

                @if($guardian->is_active && $validPhone)
                    <div class="academy-actions">
                        <a class="academy-secondary"
                           href="tel:+{{ $international }}"
                           data-en="Call Guardian"
                           data-zh="拨打电话">Call Guardian</a>

                        <a class="family-whatsapp"
                           href="https://wa.me/{{ $international }}"
                           target="_blank"
                           rel="noopener noreferrer"
                           data-en="WhatsApp"
                           data-zh="WhatsApp">WhatsApp</a>
                    </div>
                @endif

                @unless($guardian->is_active)
                    <p class="academy-muted"
                       data-en="Inactive guardian"
                       data-zh="已停用监护人">Inactive guardian</p>
                @endunless

                @if($canManage)
                <form method="POST"
                      action="{{ route('admin.students.family.update', [$student, $guardian]) }}">
                    @csrf
                    <x-management.organization-context />
                    @method('PATCH')

                    @include('management.students.family-fields', [
                        'relationship' => $guardian->pivot->relationship,
                        'primary' => $guardian->pivot->is_primary_contact,
                        'emergency' => $guardian->pivot->is_emergency_contact,
                    ])

                    <div class="academy-actions">
                        <button class="academy-primary"
                                data-en="Save Relationship"
                                data-zh="保存关系">Save Relationship</button>
                    </div>
                </form>

                <form method="POST"
                      action="{{ route('admin.students.family.destroy', [$student, $guardian]) }}"
                      class="family-unlink">
                    @csrf
                    <x-management.organization-context />
                    @method('DELETE')

                    <label class="family-check">
                        <input type="checkbox"
                               name="confirm_unlink" value="1" required>
                        <span data-en="Confirm unlink"
                              data-zh="确认解除绑定">Confirm unlink</span>
                    </label>

                    <button class="academy-secondary"
                            data-en="Unlink Guardian"
                            data-zh="解除绑定">Unlink Guardian</button>
                </form>
                @endif
            </article>
        @empty
            <p class="academy-muted"
               data-en="No guardians linked yet."
               data-zh="尚未绑定监护人。">No guardians linked yet.</p>
        @endforelse
    </section>

    @if($canManage)
    <section class="academy-panel">
        <h2 data-en="Link Existing Guardian"
            data-zh="绑定现有监护人">Link Existing Guardian</h2>

        <form method="GET">
            <div class="academy-form-grid">
                <label class="academy-field">
                    <span data-en="Search by name or phone"
                          data-zh="搜索姓名或电话号码">Search by name or phone</span>
                    <input name="search" value="{{ $search }}" maxlength="100" required>
                </label>
            </div>

            <div class="academy-actions">
                <button class="academy-secondary"
                        data-en="Search"
                        data-zh="搜索">Search</button>
            </div>
        </form>

        @if($search !== '')
            @if($available->isNotEmpty())
                <form method="POST"
                      action="{{ route('admin.students.family.store', $student) }}">
                    @csrf
                    <x-management.organization-context />

                    <input type="hidden" name="mode" value="existing">

                    <label class="academy-field">
                        <span data-en="Select Guardian"
                              data-zh="选择监护人">Select Guardian</span>

                        <select name="guardian_id" required>
                            @foreach($available as $candidate)
                                <option value="{{ $candidate->id }}">
                                    {{ $candidate->name }} · {{ $candidate->phone }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    @include('management.students.family-fields', [
                        'relationship' => '',
                        'primary' => false,
                        'emergency' => false,
                    ])

                    <div class="academy-actions">
                        <button class="academy-primary"
                                data-en="Link Guardian"
                                data-zh="绑定监护人">Link Guardian</button>
                    </div>
                </form>
            @else
                <p class="academy-muted"
                   data-en="No matching available guardians."
                   data-zh="没有符合条件的监护人。">No matching available guardians.</p>
            @endif
        @endif
    </section>

    <section class="academy-panel">
        <h2 data-en="Add New Guardian"
            data-zh="新增监护人">Add New Guardian</h2>

        <p class="academy-muted"
           data-en="Search existing guardians first to avoid duplicate records."
           data-zh="请先搜索现有监护人，避免重复建立资料。">
            Search existing guardians first to avoid duplicate records.
        </p>

        <form method="POST"
              action="{{ route('admin.students.family.store', $student) }}">
            @csrf
            <x-management.organization-context />

            <input type="hidden" name="mode" value="new">

            <div class="academy-form-grid">
                @foreach([
                    ['name','Full Name','姓名','text',true],
                    ['chinese_name','Chinese Name','中文姓名','text',false],
                    ['phone','Phone','电话号码','tel',true],
                    ['email','Email','电子邮箱','email',false],
                ] as [$field,$en,$zh,$type,$required])
                    <label class="academy-field">
                        <span data-en="{{ $en }}"
                              data-zh="{{ $zh }}">{{ $en }}</span>
                        <input type="{{ $type }}"
                               name="{{ $field }}"
                               value="{{ old('mode') === 'new' ? old($field) : '' }}"
                               @if($required) required @endif>
                    </label>
                @endforeach
            </div>

            @include('management.students.family-fields', [
                'relationship' => '',
                'primary' => false,
                'emergency' => false,
            ])

            <div class="academy-actions">
                <button class="academy-primary"
                        data-en="Create & Link Guardian"
                        data-zh="新增并绑定监护人">Create & Link Guardian</button>
            </div>
        </form>
    </section>
    @endif
</div>
@endsection
