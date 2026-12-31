<?php

namespace App\Services;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AcademyGradingAuthorization
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transactions
    ) {}

    public function context(Request $request): array
    {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        if (config('academy-modules.enforcement_enabled', false)) {
            app(AcademyModuleRuntime::class)->requireEnabled(
                (int) $organizationId,
                'grading'
            );
        }

        abort_unless(
            Schema::hasTable('academy_grading_events')
            && Schema::hasTable('academy_grading_rules')
            && Schema::hasTable('academy_grading_applications')
            && Schema::hasTable('academy_belt_promotions'),
            503,
            'Academy grading is not activated.'
        );

        return [$actor, (int) $organizationId, $role];
    }

    public function write(
        Request $request,
        int $submittedOrganizationId,
        array $allowedRoles,
        Closure $operation
    ): mixed {
        [$actor, $organizationId, $role] =
            $this->context($request);

        abort_unless(
            $organizationId === $submittedOrganizationId
            && in_array($role, $allowedRoles, true),
            403
        );

        return $this->transactions->run(
            $actor,
            function ($organization, $freshActor) use (
                $request,
                $organizationId,
                $allowedRoles,
                $operation
            ) {
                [
                    $currentActor,
                    $currentOrganizationId,
                    $currentRole,
                ] = $this->context($request);

                abort_unless(
                    (int) $organization->id === $organizationId
                    && $currentOrganizationId === $organizationId
                    && (int) $freshActor->id === (int) $currentActor->id
                    && in_array($currentRole, $allowedRoles, true),
                    403
                );

                return $operation(
                    $organization,
                    $freshActor,
                    $currentRole
                );
            }
        );
    }

    public function manageEvent(
        Request $request,
        int $organizationId,
        Closure $operation
    ): mixed {
        return $this->write(
            $request,
            $organizationId,
            ['owner', 'admin'],
            $operation
        );
    }

    public function manageFinancialRules(
        Request $request,
        int $organizationId,
        Closure $operation
    ): mixed {
        return $this->write(
            $request,
            $organizationId,
            ['owner'],
            $operation
        );
    }

    public function reviewApplication(
        Request $request,
        int $organizationId,
        Closure $operation
    ): mixed {
        return $this->write(
            $request,
            $organizationId,
            ['owner', 'coach'],
            $operation
        );
    }

    public function recordResult(
        Request $request,
        int $organizationId,
        Closure $operation
    ): mixed {
        return $this->write(
            $request,
            $organizationId,
            ['owner', 'coach'],
            $operation
        );
    }
}
