<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProtectStagedStaffRoutes
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        if (
            config('organization.authorization_enabled', false)
            && $request->routeIs('admin.staff.*')
            && ! $request->routeIs('admin.staff.index')
            && ! (
                app()->environment('testing')
                && config('organization.staff_routes_enabled', false)
            )
        ) {
            abort(403);
        }

        return $next($request);
    }
}
