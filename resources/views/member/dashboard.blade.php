@extends('layouts.auth')

@section('title', 'Member Portal | 1MA Digital')

@section('content')

<section class="auth-content">

    <h1 data-en="Member Portal"
        data-zh="会员中心">
        Member Portal
    </h1>

    <p class="auth-description">
        {{ auth()->user()->name }}
    </p>

    <div class="auth-divider"></div>


    @php
        $gradingParentAvailable = false;

        if (
            config('grading.parent_enabled', false)
            && config('organization.authorization_enabled', false)
            && request()->hasSession()
            && request()->attributes->get('active_role') === 'parent'
            && ! request()->session()->exists(
                config('platform.session_key')
            )
            && auth()->check()
            && auth()->user()->is_active
            && ! auth()->user()->must_change_password
            && ! auth()->user()->isDeveloper()
            && \Illuminate\Support\Facades\Route::has(
                'academy.grading.parent'
            )
        ) {
            $gradingMembership = app(
                \App\Services\OrganizationContext::class
            )->resolve(
                auth()->user(),
                request()->session()
            );

            $gradingPermissions = app(
                \App\Services\OrganizationAuthorization::class
            );

            $gradingParentAvailable =
                $gradingMembership
                && $gradingMembership->is_active
                && request()->attributes->get('organization_id')
                    === (int) $gradingMembership->organization_id
                && $gradingPermissions->role(
                    auth()->user(),
                    request()->session()
                ) === 'parent'
                && $gradingPermissions->allows(
                    auth()->user(),
                    request()->session(),
                    'grading.view'
                )
                && \Illuminate\Support\Facades\Schema::hasTable(
                    'academy_grading_events'
                )
                && \Illuminate\Support\Facades\Schema::hasTable(
                    'academy_grading_rules'
                )
                && \Illuminate\Support\Facades\Schema::hasTable(
                    'academy_grading_applications'
                )
                && \Illuminate\Support\Facades\Schema::hasTable(
                    'academy_belt_promotions'
                )
                && \Illuminate\Support\Facades\Schema::hasColumn(
                    'academy_grading_applications',
                    'assigned_coach_profile_id'
                );
        }
    @endphp


    @php
        $competitionParentAvailable = false;

        if (
            config('competitions.registration_enabled', false)
            && config('organization.authorization_enabled', false)
            && request()->hasSession()
            && auth()->check()
            && auth()->user()->is_active
            && ! auth()->user()->must_change_password
            && ! auth()->user()->isDeveloper()
            && ! request()->session()->exists(config('platform.session_key'))
            && request()->attributes->get('active_role') === 'parent'
            && \Illuminate\Support\Facades\Route::has('academy.competitions.parent')
            && \Illuminate\Support\Facades\Schema::hasTable('academy_competition_registrations')
        ) {
            $competitionMembership = app(
                \App\Services\OrganizationContext::class
            )->resolve(auth()->user(), request()->session());

            $competitionPermissions = app(
                \App\Services\OrganizationAuthorization::class
            );

            $competitionParentAvailable =
                $competitionMembership
                && $competitionMembership->is_active
                && request()->attributes->get('organization_id')
                    === (int) $competitionMembership->organization_id
                && $competitionPermissions->role(
                    auth()->user(),
                    request()->session()
                ) === 'parent'
                && $competitionPermissions->allows(
                    auth()->user(),
                    request()->session(),
                    'competitions.view'
                );
        }
    @endphp

    @if ($competitionParentAvailable)
        <div style="margin:18px 0">
            <a href="{{ route('academy.competitions.parent') }}"
               class="primary-button"
               style="display:flex;align-items:center;justify-content:center;padding:14px;border-radius:12px">
                Competitions / 比赛报名
            </a>
        </div>
    @endif

    @if ($gradingParentAvailable)

        <div style="display:grid;gap:12px;margin:22px 0">

            <a href="{{ route('academy.grading.parent') }}"
                class="primary-button"
                style="display:flex;align-items:center;
                justify-content:center;text-decoration:none;
                min-height:48px;"
                data-en="Grading &amp; Examination"
                data-zh="升带考试与报名">
                Grading &amp; Examination
            </a>

            @if (
                \Illuminate\Support\Facades\Route::has(
                    'academy.payer.index'
                )
                && $gradingPermissions->allows(
                    auth()->user(),
                    request()->session(),
                    'payments.submit'
                )
            )
                <a href="{{ route('academy.payer.index') }}"
                    class="role-switch-back"
                    data-en="My Payments"
                    data-zh="我的付款记录">
                    My Payments
                </a>
            @endif

        </div>

    @else

        <p class="auth-description"
           data-en="Your member portal is coming soon."
           data-zh="会员中心即将开放。">
            Your member portal is coming soon.
        </p>

    @endif



        <a href="{{ route('account.role.select') }}"
           class="role-switch-back"
           data-en="Switch role"
           data-zh="切换身份">
            Switch role
        </a>

        <form method="POST"
          action="{{ route('logout') }}"
          class="auth-form">

        @csrf

        <button type="submit"
                class="primary-button"
                data-en="Sign out"
                data-zh="退出登录">
            Sign out
        </button>

    </form>

</section>

@endsection
