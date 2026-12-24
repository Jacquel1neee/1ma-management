<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyDeveloperBusinessService
{
    public function __construct(
        private AcademyDeveloperGrantService $grants,
        private PlatformDeveloperAuthorization $developers,
        private AuditLogService $audit
    ) {}

    /**
     * Execute an explicitly authorized operation.
     *
     * The scope must be supplied by trusted application code,
     * never directly by request input.
     *
     * Business handlers must use the supplied organization.
     * This service never activates normal tenant RBAC.
     */
    public function run(
        Request $request,
        int $organizationId,
        string $scope,
        Closure $operation
    ): mixed {
        $actor = $request->user();

        abort_unless(
            config('organization.authorization_enabled', false)
            && $request === app('request')
            && $actor instanceof User
            && $request->hasSession()
            && $organizationId > 0,
            403
        );

        $session = $request->session();

        // A developer business operation must not run inside
        // a technical, staff or ordinary tenant context.
        abort_if(
            $session->exists(config('platform.session_key'))
            || $session->exists(config('active-role.session_key'))
            || $session->exists(OrganizationContext::SESSION_KEY)
            || $request->attributes->get('platform_active') === true
            || $request->attributes->get('organization_id') !== null
            || $request->attributes->get('active_role') !== null,
            403
        );

        abort_unless(
            $this->developers->eligible($actor),
            403
        );

        abort_unless(
            in_array(
                $scope,
                config('developer-business.scopes', []),
                true
            ),
            403
        );

        return DB::transaction(function () use (
            $actor,
            $organizationId,
            $scope,
            $operation
        ) {
            // Match the organization-first lock order used
            // by owner-side grant and revocation operations.
            $organization = Organization::query()
                ->whereKey($organizationId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            abort_unless($organization, 403);

            $freshActor = User::query()
                ->whereKey($actor->id)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $freshActor
                && $this->developers->eligible($freshActor),
                403
            );

            $grant = $this->grants->effectiveGrant(
                $freshActor,
                $organizationId,
                $scope
            );

            abort_unless($grant, 403);

            // Do not return business data if recording the
            // mandatory access audit fails.
            //
            // No normal tenant session or membership is
            // created for the developer.
            $this->audit->record(
                module: 'developer_business',
                action: 'accessed',
                actor: $freshActor,
                subject: $grant,
                newValues: [
                    'developer_user_id' => $freshActor->id,
                    'scope' => $scope,
                    'status' => 'authorized',
                ],
                organizationId: $organizationId
            );

            return $operation($organization);
        }, 3);
    }
}
