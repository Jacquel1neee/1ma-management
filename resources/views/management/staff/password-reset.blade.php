@extends('layouts.management')

@section('title', 'Password Reset | 1MA Digital')

@section('content')

<section class="staff-page">

    <div class="staff-heading">
        <h1 data-en="Password reset successful"
            data-zh="密码重置成功">
            Password reset successful
        </h1>

        <p>{{ $staff->name }}</p>
    </div>

    <div class="staff-create-panel staff-create-form">

        <div class="staff-create-note">
            <p data-en="Copy the temporary password now and share it privately with the staff member. It cannot be retrieved later."
               data-zh="请现在复制临时密码，并私下交给员工。离开页面后无法再次查看。">
                Copy the temporary password now and share
                it privately with the staff member.
                It cannot be retrieved later.
            </p>
        </div>

        <label>
            <span data-en="Email address"
                  data-zh="电子邮箱">
                Email address
            </span>

            <input type="text"
                   value="{{ $staff->email }}"
                   readonly>
        </label>

        <label>
            <span data-en="Temporary password"
                  data-zh="临时密码">
                Temporary password
            </span>

            <input type="text"
                   id="reset-temporary-password"
                   value="{{ $temporaryPassword }}"
                   autocomplete="off"
                   spellcheck="false"
                   readonly>
        </label>

        <button type="button"
                id="copy-reset-password"
                class="staff-create-submit"
                data-en="Copy temporary password"
                data-zh="复制临时密码">
            Copy temporary password
        </button>

        <p id="reset-copy-status"
           role="status"
           aria-live="polite"></p>

        <a href="{{ route('admin.staff.edit', $staff) }}"
           class="staff-create-cancel"
           data-en="Return to staff details"
           data-zh="返回员工详情">
            Return to staff details
        </a>

    </div>

</section>

<script>
document.getElementById('copy-reset-password')
    .addEventListener('click', async () => {
        const field = document.getElementById(
            'reset-temporary-password'
        );

        const status = document.getElementById(
            'reset-copy-status'
        );

        const zh = localStorage.getItem('1ma-language') === 'zh';

        try {
            await navigator.clipboard.writeText(field.value);

            status.textContent = zh
                ? '已复制'
                : 'Copied';
        } catch {
            field.select();

            status.textContent = zh
                ? '请手动复制'
                : 'Please copy manually';
        }
    });

window.addEventListener('pagehide', () => {
    document.getElementById(
        'reset-temporary-password'
    ).value = '';
});
</script>

@endsection
