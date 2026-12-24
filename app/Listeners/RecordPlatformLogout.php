<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\PlatformAuditService;
use Illuminate\Auth\Events\Logout;
use Throwable;

class RecordPlatformLogout
{
    public function handle(Logout $event): void
    {
        if (
            $event->guard !== 'web'
            || ! $event->user instanceof User
        ) {
            return;
        }

        $request = app('request');

        if (! $request->hasSession()) {
            return;
        }

        $context = $request->session()->get(
            config('platform.session_key')
        );

        if (
            ! is_array($context)
            || ($context['user_id'] ?? null)
                !== $event->user->getKey()
            || ($context['role'] ?? null) !== 'developer'
        ) {
            return;
        }

        try {
            app(PlatformAuditService::class)
                ->recordLogout($event->user);
        } catch (Throwable $exception) {
            // Audit storage failure must never prevent logout.
            // Do not report raw SQL, bindings or credentials.
            try {
                logger()->warning(
                    'Platform logout audit unavailable.'
                );
            } catch (Throwable) {
                // Logout must remain available.
            }
        }
    }
}
