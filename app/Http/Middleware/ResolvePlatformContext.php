<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\PlatformContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolvePlatformContext
{
    public function __construct(
        private PlatformContext $context
    ) {}

    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $request->attributes->set('platform_active', false);

        if (
            ! $request->hasSession()
            || ! $this->context->selected($request->session())
        ) {
            return $next($request);
        }

        // Logout must remain available even for invalid contexts.
        if ($request->routeIs('logout')) {
            return $next($request);
        }

        $user = $request->user();

        abort_unless(
            $user instanceof User
            && $this->context->resolve(
                $user,
                $request->session()
            ),
            403
        );

        abort_unless(
            $request->routeIs(
                'platform.dashboard',
                'platform.leave'
            ),
            403
        );

        $request->attributes->set('platform_active', true);

        return $next($request);
    }
}
