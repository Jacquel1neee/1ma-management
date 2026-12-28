<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

class AcademyCoachingAuthorization
{
    public function __construct(
        private OrganizationStaffAuthorization $staff,
        private OrganizationAuthorization $authorization
    ) {}

    public function context(
        Request $request
    ): array {
        $actor = $request->user();

        abort_unless(
            config(
                'organization.authorization_enabled',
                false
            )
            && $request === app('request')
            && $actor instanceof User
            && $request->hasSession()
            && ! $request->session()->exists(
                config('platform.session_key')
            ),
            403
        );

        $fresh = User::query()->find($actor->id);

        abort_unless(
            $fresh
            && $fresh->is_active
            && ! $fresh->must_change_password
            && ! $fresh->isDeveloper(),
            403
        );

        $organizationId = $this->staff
            ->organizationId($fresh);

        $role = $this->authorization->role(
            $fresh,
            $request->session()
        );

        abort_unless(
            $organizationId !== null
            && in_array(
                $role,
                ['owner', 'admin', 'coach'],
                true
            )
            && $request->attributes->get(
                'active_role'
            ) === $role,
            403
        );

        return [
            $fresh,
            $organizationId,
            $role,
        ];
    }

    public function owner(
        Request $request,
        int $submittedOrganization
    ): array {
        [$actor, $organizationId, $role] =
            $this->context($request);

        abort_unless(
            $role === 'owner'
            && $organizationId === $submittedOrganization,
            403
        );

        return [$actor, $organizationId];
    }

    public function scheduler(
        Request $request,
        int $submittedOrganization
    ): array {
        [$actor, $organizationId, $role] =
            $this->context($request);

        abort_unless(
            in_array(
                $role,
                ['owner', 'admin'],
                true
            )
            && $organizationId
                === $submittedOrganization,
            403
        );

        return [$actor, $organizationId];
    }
}
