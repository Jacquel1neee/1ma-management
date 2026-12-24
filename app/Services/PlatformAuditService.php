<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PlatformAuditService
{
    public function record(
        User $actor,
        string $action
    ): void {
        if (! in_array($action, [
            'platform_entered',
            'platform_left',
            'platform_entry_failed',
            'platform_exit_failed',
        ], true)) {
            throw new InvalidArgumentException(
                'Unsupported platform audit action.'
            );
        }

        abort_unless(
            app(PlatformDeveloperAuthorization::class)
                ->eligible($actor),
            403
        );

        DB::table('platform_audit_logs')->insert([
            'actor_id' => $actor->getKey(),
            'action' => $action,
            'created_at' => now(),
        ]);
    }

    public function recordLogout(User $actor): void
    {
        // A former Developer must still be able to logout
        // after role revocation or account deactivation.
        // This event does not grant platform authorization.
        if (! $actor->exists || ! $actor->getKey()) {
            return;
        }

        DB::table('platform_audit_logs')->insert([
            'actor_id' => $actor->getKey(),
            'action' => 'platform_logged_out',
            'created_at' => now(),
        ]);
    }
}
