<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Hash;

class PlatformContext
{
    public function __construct(
        private PlatformDeveloperAuthorization $authorization
    ) {}

    public function selected(Session $session): bool
    {
        return $session->exists(
            config('platform.session_key')
        );
    }

    public function resolve(
        User $user,
        Session $session
    ): bool {
        if (! config('platform.monitoring_enabled', false)) {
            return false;
        }

        $context = $session->get(
            config('platform.session_key')
        );

        if (
            ! is_array($context)
            || ($context['user_id'] ?? null) !== $user->getKey()
            || ($context['role'] ?? null) !== 'developer'
            || $session->exists(config('active-role.session_key'))
            || $session->exists(config('organization.session_key'))
        ) {
            return false;
        }

        return $this->authorization->eligible($user);
    }

    public function enter(
        User $user,
        Session $session,
        string $password
    ): void {
        abort_unless(
            config('platform.monitoring_enabled', false),
            403
        );

        $fresh = User::query()->find($user->getKey());

        abort_unless(
            $fresh && $this->authorization->eligible($fresh),
            403
        );

        if (
            strlen($password) > 72
            || ! Hash::check($password, $fresh->password)
        ) {
            app(PlatformAuditService::class)
                ->record($fresh, 'platform_entry_failed');

            abort(403);
        }

        $session->regenerate(true);

        $session->forget([
            config('active-role.session_key'),
            config('organization.session_key'),
        ]);

        $session->put(
            config('platform.session_key'),
            [
                'user_id' => $fresh->getKey(),
                'role' => 'developer',
            ]
        );
    }

    public function leave(Session $session): void
    {
        $session->regenerate(true);

        $session->forget([
            config('platform.session_key'),
            config('active-role.session_key'),
            config('organization.session_key'),
        ]);
    }
}
