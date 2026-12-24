@props(['staff'])

@if(
    $staff->is_active
    && app(\App\Services\ActiveRoleAuthorization::class)
        ->isManagement(auth()->user())
    && Gate::allows('staff-policy.update', $staff)
)

<div class="staff-create-panel staff-create-form">

    <h2 data-en="Reset password"
        data-zh="重置密码">
        Reset password
    </h2>

    <p data-en="Generate a temporary password and revoke existing sessions. The staff member must change their password after signing in."
       data-zh="生成临时密码并撤销现有会话。员工下次登录时必须修改密码。">
        Generate a temporary password and revoke existing
        sessions. The staff member must change their
        password after signing in.
    </p>

    <form method="POST"
          action="{{ route('admin.staff.password.reset', $staff) }}"
          class="staff-create-form">

        @csrf

        <label>
            <span data-en="Your current password"
                  data-zh="你的当前密码">
                Your current password
            </span>

            <input type="password"
                   name="password"
                   autocomplete="current-password"
                   maxlength="72"
                   required>
        </label>

        <label style="display:flex;align-items:center">
            <input type="checkbox"
                   name="confirm_reset"
                   value="1"
                   style="width:18px;min-height:18px"
                   required>

            <span data-en="I confirm this password reset."
                  data-zh="我确认重置此员工的密码。">
                I confirm this password reset.
            </span>
        </label>

        <button type="submit"
                class="staff-create-submit"
                data-en="Generate temporary password"
                data-zh="生成临时密码">
            Generate temporary password
        </button>

    </form>

</div>

@endif
