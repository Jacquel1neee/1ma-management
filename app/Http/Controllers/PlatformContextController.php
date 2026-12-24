<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PlatformAuditService;
use App\Services\PlatformContext;
use App\Services\PlatformDeveloperAuthorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

class PlatformContextController extends Controller
{
    public function enter(
        Request $request,
        PlatformContext $context
    ): RedirectResponse {
        abort_unless(
            config('platform.monitoring_enabled', false),
            403
        );

        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $validated = $request->validate([
            'password' => ['required', 'string', 'max:72'],
        ]);

        $context->enter(
            $user,
            $request->session(),
            $validated['password']
        );

        try {
            app(PlatformAuditService::class)
                ->record($user, 'platform_entered');
        } catch (\Throwable $exception) {
            $context->leave($request->session());

            throw $exception;
        }

        return redirect()
            ->route('platform.dashboard')
            ->header('Cache-Control', 'no-store');
    }

    public function dashboard(
        Request $request,
        PlatformDeveloperAuthorization $authorization
    ): JsonResponse|Response {
        abort_unless(
            $authorization->allowsRequest(
                $request,
                'platform.health.view'
            ),
            403
        );

        // Technical monitoring will be implemented separately.
        // Never return academy business data here.

        if (! $request->expectsJson()) {
            return response()
                ->view('platform.dashboard')
                ->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'context' => 'platform',
            'role' => 'developer',
            'access' => 'read-only',
            'monitoring' => 'pending',
        ])->header('Cache-Control', 'no-store');
    }

    public function leave(
        Request $request,
        PlatformContext $context
    ): RedirectResponse {
        $user = $request->user();

        abort_unless(
            $user instanceof User
            && $request->attributes->get('platform_active') === true
            && $context->resolve($user, $request->session()),
            403
        );

        $validated = $request->validate([
            'password' => ['required', 'string', 'max:72'],
        ]);

        $fresh = User::query()->find($user->getKey());

        abort_unless($fresh, 403);

        if (
            strlen($validated['password']) > 72
            || ! Hash::check(
                $validated['password'],
                $fresh->password
            )
        ) {
            app(PlatformAuditService::class)
                ->record($fresh, 'platform_exit_failed');

            abort(403);
        }

        app(PlatformAuditService::class)
            ->record($fresh, 'platform_left');

        $context->leave($request->session());

        return redirect('/account/select-role')
            ->header('Cache-Control', 'no-store');
    }
}
