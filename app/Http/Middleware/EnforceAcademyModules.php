<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AcademyIncomingSettlementAuthorization;
use App\Services\AcademyModuleRoutes;
use App\Services\AcademyOutgoingAuthorization;
use App\Services\AcademySettlementAccessPolicy;
use App\Services\OrganizationContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceAcademyModules
{
    public function __construct(
        private AcademyModuleRoutes $routes,
        private OrganizationContext $organizations
    ) {}

    public function handle(
        Request $request,
        Closure $next
    ): Response {
        if (! config('academy-modules.enforcement_enabled', false)) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();

        if ($this->routes->modulesForRoute($routeName) === []) {
            return $next($request);
        }

        $user = $request->user();

        // Preserve existing guest authentication handling.
        if ($user === null) {
            return $next($request);
        }

        abort_unless(
            $user instanceof User
            && $request->hasSession()
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        $fresh = User::query()->find($user->getKey());

        abort_unless(
            $fresh
            && $fresh->isActive()
            && ! $fresh->must_change_password
            && ! $fresh->isDeveloper(),
            403
        );

        $membership = $this->organizations->resolve(
            $fresh,
            $request->session()
        );

        abort_unless(
            $membership !== null
            && (int) $membership->organization_id > 0
            && (int) $request->attributes->get('organization_id')
                === (int) $membership->organization_id,
            403
        );

        $organizationId = (int) $membership->organization_id;

        if (! $this->routes->allows($organizationId, $routeName)) {
            abort_unless(
                $this->allowsIncomingSettlement(
                    $request,
                    $organizationId,
                    $routeName
                ) || $this->allowsOutgoingReceiptSettlement(
                    $request,
                    $organizationId,
                    $routeName
                ),
                403,
                'This academy module is unavailable.'
            );
        }

        return $next($request);
    }

    /**
     * A disabled finance module may settle existing receipts.
     *
     * This exception never enables the finance module itself.
     * The controller and transactional receipt service must
     * independently authorize every financial record.
     */
    private function allowsIncomingSettlement(
        Request $request,
        int $organizationId,
        ?string $routeName
    ): bool {
        if (
            ! config('organization.authorization_enabled', false)
            || ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
        ) {
            return false;
        }

        $operation = match ($routeName) {
            'academy.payments.index',
            'academy.payments.proof.download' => $request->isMethod('GET')
                || $request->isMethod('HEAD')
                    ? AcademySettlementAccessPolicy::READ_HISTORY
                    : null,
            'academy.payments.review' => $request->isMethod('POST')
                ? AcademySettlementAccessPolicy::REVIEW_INCOMING
                : null,
            default => null,
        };

        if ($operation === null) {
            return false;
        }

        if ($this->routes->modulesForRoute($routeName) !== ['finance']) {
            return false;
        }

        $policy = app(AcademySettlementAccessPolicy::class);

        $mode = $policy->mode($organizationId, 'finance');

        if (
            $mode !== AcademySettlementAccessPolicy::SETTLEMENT_ONLY
            || ! $policy->permitsOperationClass($mode, $operation)
        ) {
            return false;
        }

        [$actor, $authorizedOrganizationId] = app(
            AcademyIncomingSettlementAuthorization::class
        )->receiptContext($request);

        return (int) $authorizedOrganizationId === $organizationId
            && (int) $actor->getKey() === (int) $request->user()->getKey();
    }

    /**
     * Existing outgoing receipts may be reviewed without
     * re-enabling operational finance.
     */
    private function allowsOutgoingReceiptSettlement(
        Request $request,
        int $organizationId,
        ?string $routeName
    ): bool {
        if (
            ! config('organization.authorization_enabled', false)
            || ! config('academy-modules.enforcement_enabled', false)
            || ! config('academy-modules.settlement_integration_enabled', false)
            || $this->routes->modulesForRoute($routeName) !== ['finance']
        ) {
            return false;
        }

        $operation = match ($routeName) {
            'academy.operations.outgoing.index',
            'academy.operations.outgoing.proof.download' => $request->isMethod('GET')
                || $request->isMethod('HEAD')
                    ? AcademySettlementAccessPolicy::READ_HISTORY
                    : null,
            'academy.operations.outgoing.review' => $request->isMethod('POST')
                ? AcademySettlementAccessPolicy::REVIEW_OUTGOING
                : null,
            default => null,
        };

        if ($operation === null) {
            return false;
        }

        $policy = app(AcademySettlementAccessPolicy::class);

        $mode = $policy->mode($organizationId, 'finance');

        if (
            $mode !== AcademySettlementAccessPolicy::SETTLEMENT_ONLY
            || ! $policy->permitsOperationClass(
                $mode,
                $operation
            )
        ) {
            return false;
        }

        [$actor, $authorizedOrganizationId] = app(
            AcademyOutgoingAuthorization::class
        )->context($request);

        return (int) $authorizedOrganizationId === $organizationId
            && (int) $actor->getKey() === (int) $request->user()->getKey();
    }
}
