<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordIsChanged
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {

        $user = $request->user();

        if (! $user || ! $user->must_change_password) {
            return $next($request);
        }

        if ($request->routeIs(
            'password.force.show',
            'password.force.update',
            'logout'
        )) {
            return $next($request);
        }

        if ($request->expectsJson()) {

            return response()->json([
                'message' => 'Password change required.',
                'code' => 'PASSWORD_CHANGE_REQUIRED',
            ], 403);
        }

        return redirect()
            ->route('password.force.show');
    }
}
