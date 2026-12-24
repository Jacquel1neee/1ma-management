<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationUserRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

class OrganizationStaffRoleService
{
    public function __construct(
        private OrganizationStaffAuthorization $policy,
        private OrganizationStaffService $staff,
        private ActiveRoleAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function change(
        User $actor,
        User $target,
        string $roleName,
        bool $assign,
        Request $request
    ): void {
        abort_unless(
            config('organization.authorization_enabled', false),
            403
        );

        abort_unless(
            in_array($roleName, ['admin', 'coach'], true),
            403
        );

        $organizationId = $this->policy->organizationId($actor);

        abort_if($organizationId === null, 403);

        DB::transaction(function () use (
            $actor,
            $target,
            $roleName,
            $assign,
            $request,
            $organizationId
        ) {
            $organization = Organization::query()
                ->whereKey($organizationId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $accounts = User::query()
                ->whereIn('id', [$actor->id, $target->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $actor = $accounts->get($actor->id);
            $target = $accounts->get($target->id);

            abort_unless($actor && $target, 404);

            abort_unless(
                $this->policy->organizationId($actor)
                    === $organizationId,
                403
            );

            abort_unless(
                $this->authorization->isManagement($actor),
                403
            );

            $membership = $this->staff->membership(
                $organizationId,
                $target
            );

            abort_unless($membership, 404);

            Gate::forUser($actor)->authorize(
                'staff-policy.update',
                $target
            );

            Gate::forUser($actor)->authorize(
                'staff-policy.create',
                $roleName
            );

            $role = Role::findByName($roleName, 'web');

            $oldRoles = $this->staff
                ->roles($organizationId, $target)
                ->pluck('name')
                ->sort()
                ->values()
                ->all();

            $assignment = $membership
                ->assignedRoles()
                ->where('role_id', $role->id)
                ->lockForUpdate()
                ->first();

            if ($assign === ($assignment !== null)) {
                return;
            }

            if ($assign) {
                abort_unless(
                    $role->permissions()
                        ->where('guard_name', 'web')
                        ->pluck('name')
                        ->diff(
                            $this->authorization->permissions($actor)
                        )
                        ->isEmpty(),
                    403
                );

                $assignment = new OrganizationUserRole;

                $assignment->forceFill([
                    'membership_id' => $membership->id,
                    'role_id' => $role->id,
                ])->saveOrFail();
            } else {
                $remainingRoles = array_intersect(
                    array_diff($oldRoles, [$roleName]),
                    config('active-role.staff_roles', [])
                );

                abort_if(
                    empty($remainingRoles),
                    422,
                    'At least one staff role must remain.'
                );

                $assignment->customPermissions()->delete();
                $assignment->deleteOrFail();
            }

            $newRoles = $this->staff
                ->roles($organizationId, $target)
                ->pluck('name')
                ->sort()
                ->values()
                ->all();

            $this->audit->record(
                module: 'staff',
                action: 'role_changed',
                actor: $actor,
                subject: $membership,
                oldValues: ['roles' => $oldRoles],
                newValues: ['roles' => $newRoles],
                request: $request
            );
        }, 3);
    }
}
