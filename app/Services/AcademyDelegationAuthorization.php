<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AcademyDelegationAuthorization
{
    public function __construct(
        private AcademyOwnershipService $ownership,
        private OrganizationStaffAuthorization $authorization
    ) {}

    public function organizationId(
        User $actor,
        Request $request
    ): int {
        abort_unless(
            $request === app('request')
            && $this->ownership->canManageOwnership($actor),
            403
        );

        $id = $this->authorization->organizationId($actor);

        abort_if($id === null, 403);

        return $id;
    }

    public function confirm(
        User $actor,
        int $expectedOrganizationId,
        string $password,
        Request $request
    ): void {
        abort_unless(
            $this->organizationId($actor, $request)
                === $expectedOrganizationId,
            409
        );

        if (
            strlen($password) > 72
            || ! Hash::check($password, $actor->password)
        ) {
            throw ValidationException::withMessages([
                'password' => 'Password confirmation failed.',
            ]);
        }
    }
}
