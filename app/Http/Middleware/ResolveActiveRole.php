<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ActiveRoleContext;
use App\Services\OrganizationAuthorization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveActiveRole
{
    public function __construct(
        private ActiveRoleContext $context
    ) {}

    public function handle(
        Request $request,
        Closure $next
    ): Response {

        if (
            $request->hasSession()
            && $request->session()->exists(
                config('platform.session_key')
            )
        ) {
            return $next($request);
        }

        $request->attributes->set(
            'active_role',
            null
        );

        $user = $request->user();

        if (
            ! $user instanceof User
            || ! $request->hasSession()
            || ! $user->isActive()
            || $user->must_change_password
        ) {
            return $next($request);
        }

        $session = $request->session();

        $key = config('active-role.session_key');

        $role = config('organization.authorization_enabled', false)
            ? app(OrganizationAuthorization::class)->role(
                $user,
                $session
            )
            : $this->context->resolve(
                $user,
                $session
            );

        if (
            $role !== null
            && ! $session->exists($key)
        ) {
            $session->put($key, [
                'user_id' => $user->getKey(),
                'role' => $role,
            ]);
        }

        $request->attributes->set(
            'active_role',
            $role
        );

        return $next($request);
    }
}
