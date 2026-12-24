<?php

namespace App\Services;

use Illuminate\Http\Request;

class OrganizationStaffFormContext
{
    public function __construct(
        private OrganizationStaffAuthorization $authorization
    ) {}

    public function validate(Request $request): void
    {
        abort_unless(
            config('organization.authorization_enabled', false)
            && $request->user(),
            403
        );

        $organizationId = $this->authorization
            ->organizationId($request->user());

        abort_if($organizationId === null, 403);

        $submitted = $request->input('organization_id');

        abort_unless(
            is_string($submitted) || is_int($submitted),
            403
        );

        abort_unless(
            (string) $submitted === (string) $organizationId,
            403
        );
    }
}
