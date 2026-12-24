<?php

namespace App\Http\Middleware;

use App\Services\ActiveRoleAuthorization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStaffRole
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        abort_unless(
            $request->user()
            && app(ActiveRoleAuthorization::class)
                ->isStaff($request->user()),
            403
        );

        return $next($request);
    }
}
