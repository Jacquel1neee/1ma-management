<?php

namespace App\Services;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AcademyFinanceAuthorization
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization,
        private OrganizationWriteTransaction $transactions
    ) {}

    public function context(Request $request): array
    {
        [$actor, $organizationId, $role] =
            $this->authorization->context($request);

        abort_unless($role === 'owner', 403);

        if (config('academy-modules.enforcement_enabled', false)) {
            app(AcademyModuleRuntime::class)->requireEnabled(
                (int) $organizationId,
                'finance'
            );
        }

        abort_unless(
            Schema::hasTable('academy_membership_plans')
            && Schema::hasTable('academy_invoices')
            && Schema::hasColumn(
                'academy_student_memberships',
                'billing_anchor_on'
            ),
            503,
            'Membership finance is not activated.'
        );

        return [$actor, (int) $organizationId, $role];
    }

    public function write(
        Request $request,
        int $submittedOrganizationId,
        Closure $operation
    ): mixed {
        [$actor, $organizationId] = $this->context($request);

        abort_unless(
            $organizationId === $submittedOrganizationId,
            403
        );

        return $this->transactions->run(
            $actor,
            function ($organization, $freshActor) use (
                $request,
                $organizationId,
                $operation
            ) {
                [$currentActor, $currentOrganizationId] =
                    $this->context($request);

                abort_unless(
                    (int) $organization->id === $organizationId
                    && $currentOrganizationId === $organizationId
                    && (int) $freshActor->id === (int) $currentActor->id,
                    403
                );

                return $operation(
                    $organization,
                    $freshActor
                );
            }
        );
    }
}
