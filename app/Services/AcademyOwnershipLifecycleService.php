<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AcademyOwnershipLifecycleService
{
    public function __construct(
        private AcademyOwnershipService $ownership,
        private OrganizationWriteTransaction $transaction,
        private AuditLogService $audit
    ) {}

    public function relinquish(
        User $actor,
        int $expectedOrganizationId,
        string $password,
        Request $request
    ): void {
        abort_unless(
            $request === app('request')
            && $this->ownership->canManageOwnership($actor),
            403
        );

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $expectedOrganizationId,
                $password,
                $request
            ) {
                abort_unless(
                    (int) $organization->id === $expectedOrganizationId,
                    409
                );

                abort_unless(
                    $this->ownership->canManageOwnership($freshActor),
                    403
                );

                if (
                    strlen($password) > 72
                    || ! Hash::check($password, $freshActor->password)
                ) {
                    throw ValidationException::withMessages([
                        'password' => 'Password confirmation failed.',
                    ]);
                }

                $membership = OrganizationMembership::query()
                    ->where('organization_id', $organization->id)
                    ->where('user_id', $freshActor->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->firstOrFail();

                $assignment = $membership->assignedRoles()
                    ->whereHas('role', fn ($query) => $query
                        ->where('guard_name', 'web')
                        ->where('name', 'owner'))
                    ->lockForUpdate()
                    ->firstOrFail();

                // All ownership writers must acquire the
                // organization row lock before changing ownership.
                abort_if(
                    $this->ownership->isLastActiveOwner(
                        $freshActor,
                        $freshActor
                    ),
                    422,
                    'The last active Owner cannot relinquish ownership.'
                );

                // Record while the actor still has ownership.
                // Both operations share the same transaction.
                $this->audit->record(
                    module: 'ownership',
                    action: 'owner_relinquished',
                    actor: $freshActor,
                    subject: $membership,
                    oldValues: ['owner' => true],
                    newValues: ['owner' => false],
                    request: $request,
                    organizationId: $organization->id
                );

                $assignment->customPermissions()->delete();
                $assignment->deleteOrFail();
            }
        );

        // Require context selection again after ownership changes.
        $request->session()->forget([
            config('active-role.session_key'),
            OrganizationContext::SESSION_KEY,
        ]);

        $request->session()->regenerate(true);
    }
}
