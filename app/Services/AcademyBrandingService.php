<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;

class AcademyBrandingService
{
    public function __construct(
        private OrganizationContext $context
    ) {}

    public function organization(
        Request $request
    ): ?Organization {
        if (
            ! config('organization.authorization_enabled', false)
            || ! $request->hasSession()
            || $request->session()->exists(
                config('platform.session_key')
            )
        ) {
            return null;
        }

        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $membership = $this->context->resolve(
            $user,
            $request->session()
        );

        if (
            ! $membership
            || (int) $membership->organization_id
                !== $request->attributes->get('organization_id')
        ) {
            return null;
        }

        return Organization::query()
            ->whereKey($membership->organization_id)
            ->where('is_active', true)
            ->first();
    }

    public function logoUrl(
        Request $request,
        string $variant
    ): ?string {
        if (! in_array($variant, ['light', 'dark'], true)) {
            return null;
        }

        $organization = $this->organization($request);

        if (! $organization) {
            return null;
        }

        $path = $organization->{'logo_'.$variant};

        // Only the original seeded academy may use its
        // exact bundled legacy logo.
        if (
            $organization->slug === '1ma-sungai-long'
            && $path === 'images/branding/logo-'
                .$variant.'-normalized.png'
        ) {
            return asset($path);
        }

        if (
            ! is_string($path)
            || ! AcademyLogoService::validPath(
                (int) $organization->id,
                $path
            )
        ) {
            return null;
        }

        return route('academy.branding.logo', [
            'organization' => $organization->id,
            'variant' => $variant,
        ]);
    }
}
