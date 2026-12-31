@extends('layouts.member')

@section('title', 'Parent & Student Portal | 1MA Digital')

@section('content')

@php
        $equipmentStoreAvailable = false;

        if (
            config('equipment.store_enabled', false)
            && config('equipment.preorders_enabled', false)
            && config('organization.authorization_enabled', false)
            && request()->hasSession()
            && request()->attributes->get('active_role') === 'parent'
            && auth()->user()
            && auth()->user()->is_active
            && ! auth()->user()->must_change_password
            && ! auth()->user()->isDeveloper()
            && ! request()->session()->exists(config('platform.session_key'))
            && \Illuminate\Support\Facades\Route::has('academy.equipment.store')
            && \Illuminate\Support\Facades\Schema::hasTable('academy_equipment_products')
            && \Illuminate\Support\Facades\Schema::hasTable('academy_equipment_preorders')
            && \Illuminate\Support\Facades\Schema::hasTable('academy_equipment_preorder_items')
            && \Illuminate\Support\Facades\Schema::hasTable('academy_equipment_categories')
            && \Illuminate\Support\Facades\Schema::hasTable('academy_equipment_variants')
        ) {
            $equipmentMembership = app(
                \App\Services\OrganizationContext::class
            )->resolve(auth()->user(), request()->session());

            $equipmentPermissions = app(
                \App\Services\OrganizationAuthorization::class
            );

            $equipmentStoreAvailable =
                $equipmentMembership
                && $equipmentMembership->is_active
                && request()->attributes->get('organization_id')
                    === (int) $equipmentMembership->organization_id
                && $equipmentPermissions->role(
                    auth()->user(), request()->session()
                ) === 'parent'
                && $equipmentPermissions->allows(
                    auth()->user(), request()->session(), 'store.view'
                )
                && $equipmentPermissions->allows(
                    auth()->user(), request()->session(), 'store.purchase'
                );
        }
    @endphp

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

@php
    $memberCards = [];

    if ($equipmentStoreAvailable) {
        $memberCards[] = [
            'label' => 'Equipment Store',
            'zh' => '装备商城',
            'description' => 'Browse equipment, sizes and prices.',
            'description_zh' => '浏览装备、尺寸及售价。',
            'url' => route('academy.equipment.store'),
            'icon' => 'store',
            'key' => 'equipment-parent-entry',
        ];

        $memberCards[] = [
            'label' => 'My equipment orders',
            'zh' => '我的装备订单',
            'description' => 'Check purchases and collection status.',
            'description_zh' => '查看订单与领取进度。',
            'url' => route('academy.equipment.store').'#my-orders',
            'icon' => 'orders',
            'key' => 'member-orders',
        ];
    }

    if ($gradingParentAvailable) {
        $memberCards[] = [
            'label' => 'Grading & Examination',
            'zh' => '升带考试与报名',
            'description' => 'Review examinations and applications.',
            'description_zh' => '查看考试与报名记录。',
            'url' => route('academy.grading.parent'),
            'icon' => 'grading',
            'key' => 'member-grading',
        ];
    }

    if ($competitionParentAvailable) {
        $memberCards[] = [
            'label' => 'Competitions',
            'zh' => '比赛报名',
            'description' => 'Individual and team competition entries.',
            'description_zh' => '个人与团体比赛报名。',
            'url' => route('academy.competitions.parent'),
            'icon' => 'competition',
            'key' => 'member-competitions',
        ];
    }

    $memberPaymentAvailable = false;

    if (! config('academy-modules.enforcement_enabled', false)) {
        $memberPaymentAvailable =
            $gradingParentAvailable
            && \Illuminate\Support\Facades\Route::has('academy.payer.index')
            && $gradingPermissions->allows(
                auth()->user(),
                request()->session(),
                'payments.submit'
            );
    } elseif (
        auth()->check()
        && request()->hasSession()
        && \Illuminate\Support\Facades\Route::has('academy.payer.index')
    ) {
        $paymentVisibility = app(
            \App\Services\AcademyModuleVisibility::class
        );

        $paymentPermissions = app(
            \App\Services\OrganizationAuthorization::class
        );

        $memberPaymentAvailable =
            $paymentVisibility->module(request(), 'member_portal')
            && $paymentVisibility->module(request(), 'finance')
            && $paymentPermissions->role(
                auth()->user(),
                request()->session()
            ) === 'parent'
            && $paymentPermissions->allows(
                auth()->user(),
                request()->session(),
                'payments.submit'
            );
    }

    if ($memberPaymentAvailable) {
        $memberCards[] = [
            'label' => 'My Payments',
            'zh' => '我的付款',
            'description' => 'View payment requests and transfer records.',
            'description_zh' => '查看付款要求与转账记录。',
            'url' => route('academy.payer.index'),
            'icon' => 'payment',
            'key' => 'member-payments',
        ];
    }

    $memberCards = app(
        \App\Services\AcademyModuleVisibility::class
    )->filterMemberCards(request(), $memberCards);
@endphp

<section data-ui="member-portal-dashboard" id="member-home">

    <div class="mp-hero">

        <div class="mp-kicker">MEMBER PORTAL</div>

        <h1>
            <span data-en="Welcome back,"
                  data-zh="欢迎回来，">Welcome back,</span>
            {{ auth()->user()->name }}
        </h1>

        <p data-en="Your academy activities and services in one place."
           data-zh="在这里管理您的道馆活动与会员服务。">
            Your academy activities and services in one place.
        </p>

    </div>

    @if(!empty($memberDashboard))
        @include('member.student-panel')
    @endif

    <h2 class="mp-heading" id="member-services"
        data-en="Academy services"
        data-zh="道馆服务">
        Academy services
    </h2>

    <div class="mp-grid">

        @forelse($memberCards as $card)

            <a href="{{ $card['url'] }}"
               class="mp-card"
               data-ui="{{ $card['key'] }}">

                <div class="mp-card-top">

                    <div class="mp-icon">

                        <svg viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="1.7"
                             stroke-linecap="round"
                             stroke-linejoin="round"
                             aria-hidden="true">

                            @switch($card['icon'])

                                @case('store')
                                    <path d="M4 8h16l1 13H3L4 8Z"/>
                                    <path d="M8 10V6a4 4 0 0 1 8 0v4"/>
                                    @break

                                @case('orders')
                                    <path d="M3 6l9-4 9 4v12l-9 4-9-4Z"/>
                                    <path d="M3 6l9 4 9-4M12 10v12M7 4l10 4"/>
                                    @break

                                @case('grading')
                                    <circle cx="12" cy="8" r="6"/>
                                    <path d="M8 13l-2 9 6-3 6 3-2-9"/>
                                    <path d="M10 8l1.5 1.5L15 6"/>
                                    @break

                                @case('competition')
                                    <path d="M7 3h10v6a5 5 0 0 1-10 0Z"/>
                                    <path d="M7 5H3v2a5 5 0 0 0 5 5M17 5h4v2a5 5 0 0 1-5 5"/>
                                    <path d="M12 14v5M7 21h10M9 19h6"/>
                                    @break

                                @default
                                    <rect x="2" y="5" width="20" height="14" rx="3"/>
                                    <path d="M2 10h20M6 15h5"/>

                            @endswitch

                        </svg>

                    </div>

                    <span class="mp-arrow" aria-hidden="true">↗</span>

                </div>

                <div>

                    <strong data-en="{{ $card['label'] }}"
                            data-zh="{{ $card['zh'] }}">
                        {{ $card['label'] }}
                    </strong>

                    <p data-en="{{ $card['description'] }}"
                       data-zh="{{ $card['description_zh'] }}">
                        {{ $card['description'] }}
                    </p>

                </div>

            </a>

        @empty

            <div class="mp-card">
                <strong data-en="No services available"
                        data-zh="暂无可用服务">
                    No services available
                </strong>

                <p data-en="Please contact your academy for account access."
                   data-zh="请联系道馆确认您的账号权限。">
                    Please contact your academy for account access.
                </p>
            </div>

        @endforelse

    </div>

    <div class="mp-account" id="member-account">

        <a href="{{ route('account.role.select') }}"
           data-en="Switch role"
           data-zh="切换身份">
            Switch role
        </a>

        <form method="POST" action="{{ route('logout') }}">

            @csrf

            <button type="submit"
                    data-en="Sign out"
                    data-zh="退出登录">
                Sign out
            </button>

        </form>

    </div>

</section>

@include('member.mobile-navigation')

@endsection
