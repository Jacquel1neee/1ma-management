<?php

namespace App\Services;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AcademyCompetitionAuthorization
{
    public function __construct(
        private AcademyCoachingAuthorization $context,
        private OrganizationAuthorization $permissions,
        private OrganizationWriteTransaction $transactions
    ) {}

    public function authorize(
        Request $request,
        int $organizationId,
        bool $financial = false
    ): array {
        abort_unless(
            config('competitions.management_enabled', false),
            404
        );

        [$actor, $activeOrganizationId, $role] =
            $this->context->context($request);

        abort_unless(
            (int) $activeOrganizationId === $organizationId
            && in_array(
                $role,
                $financial ? ['owner'] : ['owner', 'admin'],
                true
            )
            && $this->permissions->allows(
                $actor,
                $request->session(),
                'competitions.manage'
            ),
            403
        );

        abort_unless(
            Schema::hasTable('academy_competitions')
            && Schema::hasTable('academy_competition_divisions'),
            503
        );

        return [$actor, $role];
    }

    public function write(
        Request $request,
        int $organizationId,
        bool $financial,
        Closure $operation
    ): mixed {
        [$actor, $role] = $this->authorize(
            $request,
            $organizationId,
            $financial
        );

        return $this->transactions->run(
            $actor,
            function ($organization, $freshActor) use (
                $request,
                $organizationId,
                $financial,
                $operation,
                $role
            ) {
                [$currentActor, $currentRole] = $this->authorize(
                    $request,
                    $organizationId,
                    $financial
                );

                abort_unless(
                    (int) $organization->id === $organizationId
                    && (int) $freshActor->id === (int) $currentActor->id
                    && $role === $currentRole
                    && $this->permissions->allows(
                        $freshActor,
                        $request->session(),
                        'competitions.manage'
                    ),
                    403
                );

                return $operation($organization, $freshActor);
            }
        );
    }
}
