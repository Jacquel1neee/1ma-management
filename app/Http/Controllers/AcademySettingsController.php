<?php

namespace App\Http\Controllers;

use App\Services\AcademyBrandingService;
use App\Services\AcademyLogoService;
use App\Services\AcademyProfileService;
use App\Services\AcademySettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AcademySettingsController extends Controller
{
    public function show(
        Request $request,
        AcademyProfileService $profiles,
        AcademySettingsService $settings
    ) {
        return view('academy.settings', [
            'profile' => $profiles->profile(
                $request->user(),
                $request
            ),
            'settings' => $settings->settings(
                $request->user(),
                $request
            ),
        ]);
    }

    public function profile(
        Request $request,
        AcademyProfileService $profiles
    ) {
        $id = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
        ]);

        $profiles->update(
            $request->user(),
            (int) $id['organization_id'],
            $request->except(['_token', 'organization_id']),
            $request
        );

        return redirect()->route('academy.settings.show')
            ->with('status', 'Academy profile updated.');
    }

    public function settings(
        Request $request,
        AcademySettingsService $settings
    ) {
        $id = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
        ]);

        $settings->update(
            $request->user(),
            (int) $id['organization_id'],
            $request->except(['_token', 'organization_id']),
            $request
        );

        return redirect()->route('academy.settings.show')
            ->with('status', 'Academy settings updated.');
    }

    public function upload(
        Request $request,
        string $variant,
        AcademyLogoService $logos
    ) {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'logo' => ['required', 'file'],
        ]);

        $logos->replace(
            $request->user(),
            (int) $validated['organization_id'],
            $variant,
            $validated['logo'],
            $request
        );

        return redirect()->route('academy.settings.show')
            ->with('status', 'Academy logo updated.');
    }

    public function removeLogo(
        Request $request,
        string $variant,
        AcademyLogoService $logos
    ) {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
        ]);

        $logos->remove(
            $request->user(),
            (int) $validated['organization_id'],
            $variant,
            $request
        );

        return redirect()->route('academy.settings.show')
            ->with('status', 'Academy logo removed.');
    }

    public function logo(
        Request $request,
        int $organization,
        string $variant,
        AcademyBrandingService $branding
    ) {
        $current = $branding->organization($request);

        abort_unless(
            $current && (int) $current->id === $organization,
            404
        );

        abort_unless(
            in_array($variant, ['light', 'dark'], true),
            404
        );

        $path = $current->{'logo_'.$variant};

        abort_unless(
            is_string($path)
            && AcademyLogoService::validPath($organization, $path),
            404
        );

        $disk = Storage::disk('local');

        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
