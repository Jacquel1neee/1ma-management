<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OrganizationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrganizationSwitchController extends Controller
{
    public function index(
        Request $request,
        OrganizationContext $context
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            $user instanceof User
            && $user->isActive()
            && ! $user->must_change_password,
            403
        );

        $organizations = $context
            ->availableOrganizations($user)
            ->map(fn ($organization) => [
                'id' => $organization->id,
                'name' => $organization->name,
                'slug' => $organization->slug,
                'active' => (
                    (int) $organization->id
                    === $request->attributes->get('organization_id')
                ),
            ])
            ->values();

        return response()->json([
            'switching_enabled' => (bool) config(
                'organization.switching_enabled',
                false
            ),
            'active_organization_id' => $request
                ->attributes
                ->get('organization_id'),
            'organizations' => $organizations,
        ])->header(
            'Cache-Control',
            'no-store, private'
        );
    }

    public function store(
        Request $request,
        OrganizationContext $context
    ): RedirectResponse {
        abort_unless(
            config('organization.switching_enabled', false),
            403
        );

        $user = $request->user();

        abort_unless(
            $user instanceof User
            && $user->isActive()
            && ! $user->must_change_password,
            403
        );

        $validated = $request->validate([
            'organization_id' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);

        $context->switchTo(
            $user,
            $request->session(),
            (int) $validated['organization_id']
        );

        return redirect('/dashboard');
    }
}
