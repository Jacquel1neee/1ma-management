<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class StaffManagementService
{
    public function __construct(
        private AuditLogService $audit
    ) {}

    public function updateName(
        User $actor,
        User $target,
        string $name,
        Request $request
    ): void {

        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

        DB::transaction(function () use (
            $actor, $target, $name, $request
        ) {
            $accounts = User::query()
                ->whereIn('id', [$actor->id, $target->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $actor = $accounts->get($actor->id);
            $target = $accounts->get($target->id);

            abort_unless($actor && $target, 404);

            Gate::forUser($actor)->authorize(
                'staff-policy.update',
                $target
            );

            $name = trim($name);

            if ($target->name === $name) {
                return;
            }

            $oldName = $target->name;

            $target->forceFill([
                'name' => $name,
            ])->saveOrFail();

            $this->audit->record(
                module: 'staff',
                action: 'updated',
                actor: $actor,
                subject: $target,
                oldValues: ['name' => $oldName],
                newValues: ['name' => $name],
                request: $request
            );
        }, 3);
    }

    public function changeStatus(
        User $actor,
        User $target,
        bool $active,
        ?string $reason,
        Request $request
    ): void {

        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

        DB::transaction(function () use (
            $actor, $target, $active, $reason, $request
        ) {
            // Serialize account-status changes.
            $accounts = User::query()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $actor = $accounts->get($actor->id);
            $target = $accounts->get($target->id);

            abort_unless($actor && $target, 404);

            Gate::forUser($actor)->authorize(
                'staff-policy.change-status',
                [$target, $active]
            );

            if ($target->is_active === $active) {
                return;
            }

            $oldValues = [
                'is_active' => $target->is_active,
                'deactivated_by' => $target->deactivated_by,
                'deactivated_at' => $target->deactivated_at?->toISOString(),
            ];

            $target->forceFill([
                'is_active' => $active,
                'deactivated_by' => $active ? null : $actor->id,
                'deactivated_at' => $active ? null : now(),
                'deactivation_reason' => $active ? null : $reason,
                'remember_token' => Str::random(60),
            ])->saveOrFail();

            app(OrganizationPermissionSyncService::class)
                ->sync($target);

            DB::table('sessions')
                ->where('user_id', $target->id)
                ->delete();

            $this->audit->record(
                module: 'staff',
                action: $active ? 'activated' : 'deactivated',
                actor: $actor,
                subject: $target,
                oldValues: $oldValues,
                newValues: [
                    'is_active' => $target->is_active,
                    'deactivated_by' => $target->deactivated_by,
                    'deactivated_at' => $target->deactivated_at?->toISOString(),
                ],
                request: $request
            );
        }, 3);
    }
}
