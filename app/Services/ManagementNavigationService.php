<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ManagementNavigationService
{
    private function gradingNavigationAvailable(
        Request $request,
        string $role
    ): bool {
        if (
            ! config('organization.authorization_enabled')
            || ! $request->hasSession()
            || ! $request->user()
            || $request->user()->isDeveloper()
            || $request->session()->exists(
                config('platform.session_key')
            )
        ) {
            return false;
        }

        $enabled = match ($role) {
            'owner', 'admin' => config(
                'grading.management_enabled',
                false
            ),
            'coach' => config(
                'grading.workflow_enabled',
                false
            ),
            default => false,
        };

        if (! $enabled) {
            return false;
        }

        $actor = $request->user()->fresh();

        if (
            ! $actor
            || ! $actor->is_active
            || $actor->must_change_password
            || $actor->isDeveloper()
        ) {
            return false;
        }

        $permissions = app(OrganizationAuthorization::class);

        $membership = app(OrganizationContext::class)
            ->resolve(
                $actor,
                $request->session()
            );

        if (
            ! $membership
            || ! $membership->is_active
            || $request->attributes->get('organization_id')
                !== (int) $membership->organization_id
            || $permissions->role(
                $actor,
                $request->session()
            ) !== $role
            || ! $permissions->allows(
                $actor,
                $request->session(),
                'grading.view'
            )
        ) {
            return false;
        }

        if (
            ! Schema::hasTable('academy_grading_events')
            || ! Schema::hasTable('academy_grading_rules')
            || ! Schema::hasTable('academy_grading_applications')
            || ! Schema::hasTable('academy_belt_promotions')
            || ! Schema::hasColumn(
                'academy_grading_applications',
                'assigned_coach_profile_id'
            )
        ) {
            return false;
        }

        if ($role === 'coach') {
            return DB::table(
                'academy_coach_profiles'
            )
                ->where(
                    'organization_id',
                    $membership->organization_id
                )
                ->where('user_id', $actor->id)
                ->where('is_active', true)
                ->exists();
        }

        return true;
    }

    private function originalItems(Request $request, array $items): array
    {
        $role = $request->attributes->get('active_role');

        $enabled =
            config('organization.authorization_enabled', false)
            && $request->user()
            && ! $request->user()->isDeveloper()
            && in_array($role, ['owner', 'admin', 'coach'], true);

        $mapping = [
            'Coaches' => [
                'academy.coaching.index',
                ['academy.coaching.*', 'academy.operations.schedule'],
                ['owner', 'admin', 'coach'],
            ],
            'Attendance' => [
                'academy.attendance.index',
                ['academy.attendance.*', 'academy.operations.history'],
                ['owner', 'admin', 'coach'],
            ],
            'Teaching Records' => [
                'academy.teaching.index',
                ['academy.teaching.*'],
                ['owner', 'admin', 'coach'],
            ],
            'Payments' => ['academy.payments.index', ['academy.payments.*'], ['owner']],
            'Membership' => [
                'academy.memberships.index',
                ['academy.memberships.*'],
                ['owner'],
            ],
            'Payroll' => [
                'academy.operations.payroll',
                ['academy.operations.payroll'],
                ['owner', 'coach'],
            ],
            'Settings' => [
                'academy.settings.show',
                ['academy.settings.*', 'academy.ownership.*'],
                ['owner'],
            ],
        ];

        $result = [];

        foreach ($items as $item) {

            $visible = Gate::allows($item['permission']);
            $route = $item['route'];
            $patterns = [$route];
            $available = Route::has($route);

            if ($enabled && isset($mapping[$item['label']])) {

                [$route, $patterns, $roles] =
                    $mapping[$item['label']];

                $visible = in_array($role, $roles, true);
                $available = $visible && Route::has($route);

                if ($item['label'] === 'Membership') {
                    $available = $available
                        && Schema::hasTable(
                            'academy_membership_plans'
                        )
                        && Schema::hasTable(
                            'academy_invoices'
                        )
                        && Schema::hasColumn(
                            'academy_student_memberships',
                            'billing_anchor_on'
                        );
                }

                if ($item['label'] === 'Settings') {

                    $visible = $visible
                        || Gate::allows($item['permission']);

                    $available = $available
                        && app(AcademyOwnershipService::class)
                            ->canManageOwnership($request->user());
                }
            }

            if (
                ($item['permission'] ?? null) === 'competitions.view'
                && $enabled
            ) {
                $competitionRole = $request->attributes->get(
                    'active_role'
                );

                $competitionActor = $request->user();

                $competitionPermissions = app(
                    OrganizationAuthorization::class
                );

                $available = false;

                if (
                    config('competitions.management_enabled', false)
                    && $competitionActor
                    && $competitionActor->is_active
                    && ! $competitionActor->must_change_password
                    && ! $competitionActor->isDeveloper()
                    && ! $request->session()->exists(
                        config('platform.session_key')
                    )
                    && in_array(
                        $competitionRole,
                        ['owner', 'admin'],
                        true
                    )
                    && $competitionPermissions->role(
                        $competitionActor,
                        $request->session()
                    ) === $competitionRole
                    && $competitionPermissions->allows(
                        $competitionActor,
                        $request->session(),
                        'competitions.view'
                    )
                    && $competitionPermissions->allows(
                        $competitionActor,
                        $request->session(),
                        'competitions.manage'
                    )
                    && Schema::hasTable('academy_competitions')
                    && Schema::hasTable('academy_competition_divisions')
                    && Schema::hasColumn(
                        'academy_competition_divisions',
                        'team_fee_mode'
                    )
                ) {
                    $competitionMembership = app(
                        OrganizationContext::class
                    )->resolve(
                        $competitionActor,
                        $request->session()
                    );

                    if (
                        $competitionMembership
                        && $competitionMembership->is_active
                        && $request->attributes->get('organization_id')
                            === (int) $competitionMembership->organization_id
                    ) {
                        $route = 'academy.competitions.index';
                        $patterns = ['academy.competitions.*'];
                        $available = Route::has($route);
                        $visible = true;
                    }
                }
            }

            if (
                ($item['permission'] ?? null) === 'competitions.view'
                && $enabled
                && $request->attributes->get('active_role') === 'coach'
                && config('competitions.registration_enabled', false)
                && $request->user()
                && $request->user()->is_active
                && ! $request->user()->must_change_password
                && ! $request->user()->isDeveloper()
                && ! $request->session()->exists(config('platform.session_key'))
                && Schema::hasTable('academy_competition_registrations')
                && Schema::hasTable('academy_coach_profiles')
            ) {
                $competitionCoach = $request->user();

                $competitionPermissions = app(
                    OrganizationAuthorization::class
                );

                $competitionMembership = app(
                    OrganizationContext::class
                )->resolve($competitionCoach, $request->session());

                if (
                    $competitionMembership
                    && $competitionMembership->is_active
                    && $request->attributes->get('organization_id')
                        === (int) $competitionMembership->organization_id
                    && $competitionPermissions->role(
                        $competitionCoach,
                        $request->session()
                    ) === 'coach'
                    && $competitionPermissions->allows(
                        $competitionCoach,
                        $request->session(),
                        'competitions.approve'
                    )
                    && DB::table(
                        'academy_coach_profiles'
                    )
                        ->where(
                            'organization_id',
                            $competitionMembership->organization_id
                        )
                        ->where('user_id', $competitionCoach->id)
                        ->where('is_active', true)
                        ->exists()
                ) {
                    $route = 'academy.competitions.review';
                    $patterns = ['academy.competitions.*'];
                    $available = Route::has($route);
                    $visible = true;
                    $item['label'] = 'Competition Review';
                    $item['zh'] = '比赛审核';
                }
            }

            if (
                ($item['permission'] ?? null) === 'grading.view'
                && $enabled
            ) {
                $role = $request->attributes->get('active_role');

                if ($this->gradingNavigationAvailable($request, $role)) {
                    $route = $role === 'coach'
                        ? 'academy.grading.review'
                        : 'academy.grading.index';

                    $patterns = ['academy.grading.*'];
                    $available = Route::has($route);
                    $visible = true;

                    if ($role === 'coach') {
                        $item['label'] = 'Grading Review';
                        $item['zh'] = '考试审核';
                    }
                } else {
                    $available = false;
                }
            }

            if (
                ($item['permission'] ?? null) === 'store.manage-products'
                && $enabled
            ) {
                $visible = false;
                $available = false;

                if (
                    config('equipment.management_enabled', false)
                    && config('equipment.finance_enabled', false)
                    && config('equipment.preorders_enabled', false)
                    && config('organization.authorization_enabled', false)
                    && $request->attributes->get('active_role') === 'owner'
                    && $request->hasSession()
                    && $request->user()
                    && ! $request->session()->exists(config('platform.session_key'))
                    && Schema::hasTable('academy_equipment_preorders')
                    && Schema::hasTable('academy_equipment_preorder_items')
                    && Schema::hasTable('academy_invoices')
                    && Schema::hasTable('academy_payment_authorizations')
                    && Schema::hasTable('academy_payment_submissions')
                    && Schema::hasTable('academy_payment_allocations')
                    && Schema::hasTable('academy_payment_receipt_events')
                    && Schema::hasTable('academy_notifications')
                ) {
                    $equipmentOrg = $request->attributes->get('organization_id');

                    if (is_int($equipmentOrg) && $equipmentOrg > 0) {
                        try {
                            app(AcademyEquipmentAuthorization::class)
                                ->authorize(
                                    $request,
                                    $equipmentOrg,
                                    'store.manage-orders',
                                    true
                                );

                            $route = 'academy.equipment.index';
                            $patterns = ['academy.equipment.*'];
                            $available = Route::has($route);
                            $visible = $available;
                            $item['label'] = 'Equipment';
                            $item['zh'] = '装备管理';
                        } catch (HttpExceptionInterface $e) {
                            if (! in_array($e->getStatusCode(), [403, 404, 503], true)) {
                                throw $e;
                            }

                            $visible = false;
                            $available = false;
                        }
                    }
                }
            }

            if (! $visible) {
                continue;
            }

            $result[] = array_merge($item, [
                'route' => $route,
                'available' => $available,
                'active' => $available
                    && $request->routeIs(...$patterns),
            ]);
        }

        return $result;
    }

    public function items(
        Request $request,
        array $items
    ): array {
        $resolved = $this->originalItems($request, $items);

        if (! config('organization.authorization_enabled')) {
            return app(AcademyModuleVisibility::class)
                ->filterNavigation($request, $resolved);
        }

        $notificationHeader = app(
            AcademyNotificationInbox::class
        )->header($request);

        foreach ($resolved as &$item) {
            if (
                ($item['permission'] ?? null) === 'notifications.view'
                || ($item['route'] ?? null) === 'admin.notifications.index'
                || in_array(
                    $item['label'] ?? '',
                    ['Notifications', 'Alerts'],
                    true
                )
            ) {
                $item['route'] = 'academy.notifications.index';

                $item['available'] = $notificationHeader !== null
                    && Route::has(
                        'academy.notifications.index'
                    );

                $item['active'] = $item['available']
                    && $request->routeIs('academy.notifications.*');
            }

            if (($item['route'] ?? null) === 'academy.payments.index') {
                $item['available'] = $item['available']
                    && Schema::hasTable(
                        'academy_payment_receipt_events'
                    )
                    && Schema::hasTable(
                        'academy_payment_authorizations'
                    )
                    && Schema::hasTable(
                        'academy_notifications'
                    );

                $item['active'] = $item['available']
                    && $request->routeIs(
                        'academy.payments.*',
                        'academy.operations.outgoing.*'
                    );
            }

            if (
                ($item['route'] ?? null) === 'academy.operations.payroll'
                && $request->attributes->get('active_role') === 'coach'
            ) {
                $item['active'] = $item['available']
                    && $request->routeIs(
                        'academy.operations.payroll',
                        'academy.operations.outgoing.*'
                    );
            }
        }

        unset($item);

        $filtered = app(AcademyModuleVisibility::class)
            ->filterNavigation($request, $resolved);

        $filtered = $this->appendIncomingSettlement(
            $request,
            $resolved,
            $filtered
        );

        return $this->appendOutgoingSettlement(
            $request,
            $filtered
        );
    }

    private function appendIncomingSettlement(
        Request $request,
        array $resolved,
        array $filtered
    ): array {
        if (
            ! config('organization.authorization_enabled', false)
            || ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
            || $request->attributes->get('active_role') !== 'owner'
            || ! $request->hasSession()
            || ! $request->user()
            || $request->user()->isDeveloper()
            || $request->session()->exists(config('platform.session_key'))
            || ! Route::has('academy.payments.index')
        ) {
            return $filtered;
        }

        $organizationId = $request->attributes->get('organization_id');

        if (
            ! is_int($organizationId)
            || $organizationId < 1
            || app(AcademySettlementAccessPolicy::class)->mode(
                $organizationId,
                'finance'
            ) !== AcademySettlementAccessPolicy::SETTLEMENT_ONLY
        ) {
            return $filtered;
        }

        try {
            [$actor, $authorizedOrganizationId] = app(
                AcademyIncomingSettlementAuthorization::class
            )->receiptContext($request);
        } catch (HttpExceptionInterface $e) {
            if (! in_array($e->getStatusCode(), [403, 404, 503], true)) {
                throw $e;
            }

            return $filtered;
        }

        if (
            (int) $authorizedOrganizationId !== $organizationId
            || (int) $actor->getKey() !== (int) $request->user()->getKey()
            || ! Schema::hasTable('academy_payment_receipt_events')
            || ! Schema::hasTable('academy_payment_authorizations')
            || ! Schema::hasColumn(
                'academy_payment_submissions',
                'recipient_user_id'
            )
        ) {
            return $filtered;
        }

        $hasHistory = DB::table('academy_payment_submissions')
            ->where('organization_id', $organizationId)
            ->where('recipient_user_id', $actor->id)
            ->where('submitted_by', '!=', $actor->id)
            ->whereIn('status', ['pending', 'confirmed', 'disputed'])
            ->exists();

        if (! $hasHistory) {
            return $filtered;
        }

        foreach ($filtered as $item) {
            if (($item['route'] ?? null) === 'academy.payments.index') {
                return $filtered;
            }
        }

        foreach ($resolved as $item) {
            if (
                ($item['route'] ?? null) !== 'academy.payments.index'
                || ! ($item['available'] ?? false)
            ) {
                continue;
            }

            $filtered[] = array_merge($item, [
                'label' => 'Payment Settlement',
                'zh' => '历史收款结算',
                'available' => true,
                'active' => $request->routeIs(
                    'academy.payments.index',
                    'academy.payments.review',
                    'academy.payments.proof.download'
                ),
            ]);

            break;
        }

        return $filtered;
    }

    private function appendOutgoingSettlement(
        Request $request,
        array $filtered
    ): array {
        if (
            ! config('organization.authorization_enabled', false)
            || ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
            || ! $request->hasSession()
            || ! $request->user()
            || $request->user()->isDeveloper()
            || $request->session()->exists(config('platform.session_key'))
            || ! Route::has('academy.operations.outgoing.index')
        ) {
            return $filtered;
        }

        $organizationId = app(
            AcademyModuleVisibility::class
        )->organizationId($request);

        if ($organizationId === null) {
            return $filtered;
        }

        $policy = app(AcademySettlementAccessPolicy::class);

        $mode = $policy->mode(
            $organizationId,
            'finance'
        );

        if (
            $mode !== AcademySettlementAccessPolicy::SETTLEMENT_ONLY
            || ! $policy->permitsOperationClass(
                $mode,
                AcademySettlementAccessPolicy::READ_HISTORY
            )
        ) {
            return $filtered;
        }

        try {
            [$actor, $authorizedOrganizationId, $role] = app(
                AcademyOutgoingAuthorization::class
            )->context($request);
        } catch (HttpExceptionInterface $e) {
            if (! in_array($e->getStatusCode(), [403, 404, 503], true)) {
                throw $e;
            }

            return $filtered;
        }

        if (
            $authorizedOrganizationId !== $organizationId
            || (int) $actor->getKey() !== (int) $request->user()->getKey()
            || $role !== $request->attributes->get('active_role')
            || ! in_array($role, ['owner', 'admin', 'coach'], true)
        ) {
            return $filtered;
        }

        $actorId = (int) $actor->getKey();

        $hasHistory = DB::table('academy_outgoing_submissions')
            ->where('organization_id', $organizationId)
            ->whereColumn('payer_user_id', '!=', 'recipient_user_id')
            ->whereIn('status', ['pending', 'confirmed', 'disputed'])
            ->where(function ($query) use ($actorId, $role) {
                $query->where('recipient_user_id', $actorId);

                if ($role === 'owner') {
                    $query->orWhere('payer_user_id', $actorId);
                }
            })
            ->exists();

        if (! $hasHistory) {
            return $filtered;
        }

        foreach ($filtered as $item) {
            if (
                ($item['route'] ?? null)
                    === 'academy.operations.outgoing.index'
            ) {
                return $filtered;
            }
        }

        $icon = null;

        foreach (config('management.navigation', []) as $item) {
            if (
                in_array(
                    $item['label'] ?? null,
                    ['Payroll', 'Payments'],
                    true
                )
                && is_string($item['icon'] ?? null)
                && $item['icon'] !== ''
            ) {
                $icon = $item['icon'];

                break;
            }
        }

        if ($icon === null) {
            return $filtered;
        }

        $filtered[] = [
            'label' => 'Outgoing Settlement',
            'zh' => '历史出款结算',
            'route' => 'academy.operations.outgoing.index',
            'icon' => $icon,
            'available' => true,
            'active' => $request->routeIs(
                'academy.operations.outgoing.index',
                'academy.operations.outgoing.review',
                'academy.operations.outgoing.proof.download'
            ),
        ];

        return $filtered;
    }
}
