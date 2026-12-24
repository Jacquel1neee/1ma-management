<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;

class RecordSuccessfulLogin
{
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        if (! $event->user instanceof User) {
            return;
        }

        if (! $event->user->isActive()) {
            return;
        }

        $event->user->forceFill([
            'last_login_at' => now(),
        ])->save();
    }
}
