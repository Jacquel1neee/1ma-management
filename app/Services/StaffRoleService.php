<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class StaffRoleService
{
    public function __construct(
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
        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

        abort_unless(
            in_array($roleName, ['admin', 'coach'], true),
            403
        );

        DB::transaction(function () use (
            $actor, $target, $roleName, $assign, $request
        ) {
            $accounts = User::query()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $actor = $accounts->get($actor->id);
            $target = $accounts->get($target->id);

            abort_unless($actor && $target, 404);

            abort_unless(
                $this->authorization->isManagement($actor),
                403
            );

            Gate::forUser($actor)->authorize(
                'staff-policy.update',
                $target
            );

            Gate::forUser($actor)->authorize(
                'staff-policy.create',
                $roleName
            );

            $role = Role::findByName($roleName, 'web');

            $oldRoles = $target->roles()
                ->where('guard_name', 'web')
                ->pluck('name')
                ->sort()
                ->values()
                ->all();

            $alreadyAssigned = in_array(
                $roleName,
                $oldRoles,
                true
            );

            if ($assign === $alreadyAssigned) {
                return;
            }

            if ($assign) {
                $target->assignRole($role);

                app(OrganizationPermissionSyncService::class)
                    ->sync($target);
            } else {
                $remainingStaffRoles = array_intersect(
                    array_diff($oldRoles, [$roleName]),
                    config('active-role.staff_roles')
                );

                abort_if(
                    empty($remainingStaffRoles),
                    422,
                    'At least one staff role must remain.'
                );

                $target->rolePermissions()
                    ->where('role_id', $role->id)
                    ->delete();

                $target->removeRole($role);

                app(OrganizationPermissionSyncService::class)
                    ->sync($target);
            }

            $target->forceFill([
                'remember_token' => Str::random(60),
            ])->saveOrFail();

            DB::table('sessions')
                ->where('user_id', $target->id)
                ->delete();

            $newRoles = $target->roles()
                ->where('guard_name', 'web')
                ->pluck('name')
                ->sort()
                ->values()
                ->all();

            $this->audit->record(
                module: 'staff',
                action: 'role_changed',
                actor: $actor,
                subject: $target,
                oldValues: ['roles' => $oldRoles],
                newValues: ['roles' => $newRoles],
                request: $request
            );
        }, 3);
    }
}
