<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\OrganizationContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveOrganizationContext
{
    public function __construct(
        private OrganizationContext $context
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
            'organization_id',
            null
        );

        $request->attributes->set(
            'organization_membership',
            null
        );

        $request->attributes->set(
            'organization',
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

        $membership = $this->context->resolve(
            $user,
            $request->session()
        );

        if (! $membership) {
            return $next($request);
        }

        $organization = $membership->organization;

        if (! $organization || ! $organization->is_active) {
            return $next($request);
        }

        if (! $request->session()->exists(
            OrganizationContext::SESSION_KEY
        )) {
            $request->session()->put(
                OrganizationContext::SESSION_KEY,
                [
                    'user_id' => $user->getKey(),
                    'organization_id' => (int) $organization->id,
                ]
            );
        }

        $request->attributes->set(
            'organization_id',
            (int) $organization->id
        );

        $request->attributes->set(
            'organization_membership',
            $membership
        );

        $request->attributes->set(
            'organization',
            $organization
        );

        return $next($request);
    }
}
