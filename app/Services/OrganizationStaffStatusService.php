<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class OrganizationStaffStatusService
{
    public function __construct(
        private OrganizationWriteTransaction $transaction,
        private OrganizationStaffService $staff,
        private AuditLogService $audit
    ) {}

    public function change(
        User $actor,
        User $target,
        bool $active,
        ?string $reason,
        Request $request
    ): void {
        if (! $active && (
            $reason === null
            || trim($reason) === ''
            || mb_strlen($reason) > 500
        )) {
            throw ValidationException::withMessages([
                'reason' => 'A valid deactivation reason is required.',
            ]);
        }

        $this->transaction->run(
            $actor,
            function (
                Organization $organization,
                User $freshActor
            ) use (
                $target,
                $active,
                $reason,
                $request
            ) {
                $freshTarget = User::query()
                    ->whereKey($target->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $membership = $this->staff
                    ->query($organization->id)
                    ->where('user_id', $freshTarget->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                Gate::forUser($freshActor)->authorize(
                    'staff-policy.change-status',
                    [$freshTarget, $active]
                );

                if ($membership->is_active === $active) {
                    return;
                }

                if ($active && ! $freshTarget->is_active) {
                    throw ValidationException::withMessages([
                        'active' => 'The global account is inactive.',
                    ]);
                }

                $old = [
                    'is_active' => $membership->is_active,
                ];

                $membership->forceFill([
                    'is_active' => $active,
                ])->saveOrFail();

                $this->audit->record(
                    module: 'staff',
                    action: $active
                        ? 'activated'
                        : 'deactivated',
                    actor: $freshActor,
                    subject: $membership,
                    oldValues: $old,
                    newValues: [
                        'is_active' => $active,
                        'reason' => $active
                            ? null
                            : trim($reason),
                    ],
                    request: $request,
                    organizationId: $organization->id
                );
            }
        );
    }
}
