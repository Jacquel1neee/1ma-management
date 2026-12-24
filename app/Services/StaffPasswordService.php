<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffPasswordService
{
    public function __construct(
        private ActiveRoleAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function reset(
        User $actor,
        User $target,
        string $password,
        Request $request
    ): string {

        abort_if(
            config('organization.authorization_enabled', false),
            403
        );

        return DB::transaction(function () use (
            $actor, $target, $password, $request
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

            abort_unless(
                $this->authorization->isManagement($actor),
                403
            );

            Gate::forUser($actor)->authorize(
                'staff-policy.update',
                $target
            );

            abort_unless($target->is_active, 403);

            if (
                strlen($password) > 72
                || ! Hash::check($password, $actor->password)
            ) {
                throw ValidationException::withMessages([
                    'password' => __('auth.password'),
                ]);
            }

            $temporaryPassword = Str::random(24).'A1!';

            $oldFlag = $target->must_change_password;

            $target->forceFill([
                'password' => Hash::make($temporaryPassword),
                'must_change_password' => true,
                'remember_token' => Str::random(60),
            ])->saveOrFail();

            DB::table('sessions')
                ->where('user_id', $target->id)
                ->delete();

            $this->audit->record(
                module: 'staff',
                action: 'password_reset',
                actor: $actor,
                subject: $target,
                oldValues: [
                    'must_change_password' => $oldFlag,
                ],
                newValues: [
                    'must_change_password' => true,
                ],
                request: $request
            );

            return $temporaryPassword;
        }, 3);
    }
}
