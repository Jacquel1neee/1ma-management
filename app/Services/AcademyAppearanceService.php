<?php

namespace App\Services;

use App\Models\OrganizationSetting;
use Illuminate\Http\Request;

class AcademyAppearanceService
{
    public function __construct(
        private AcademyBrandingService $branding
    ) {}

    public function resolve(Request $request): array
    {
        $organization = $this->branding
            ->organization($request);

        if (! $organization) {
            return [
                'organization_id' => null,
                'name' => '1MA Digital',
                'footer_name' => 'One Martial Art',
                'locale' => 'en',
                'primary_color' => '#df2029',
                'secondary_color' => '#64748b',
                'hover_color' => '#bf1720',
                'tagline' => 'ONE TEAM. ONE DREAM.',
            ];
        }

        $legacy = $organization->slug === '1ma-sungai-long';

        $setting = OrganizationSetting::query()
            ->where('organization_id', $organization->id)
            ->where('key', 'branding_contact')
            ->first();

        $stored = $setting?->value;

        if (! is_array($stored)) {
            $stored = [];
        }

        $primary = $this->color(
            $stored['primary_color'] ?? null,
            $legacy ? '#df2029' : '#334155'
        );

        $secondary = $this->color(
            $stored['secondary_color'] ?? null,
            '#64748b'
        );

        $tagline = $stored['tagline'] ?? null;

        if (! is_string($tagline)) {
            $tagline = $legacy
                ? 'ONE TEAM. ONE DREAM.'
                : null;
        }

        return [
            'organization_id' => (int) $organization->id,
            'name' => $organization->name,
            'footer_name' => $organization->name,
            'locale' => in_array(
                $organization->locale,
                ['en', 'zh'],
                true
            ) ? $organization->locale : 'en',
            'primary_color' => $primary,
            'secondary_color' => $secondary,
            'hover_color' => $this->darken($primary),
            'tagline' => $tagline,
        ];
    }

    private function color(
        mixed $value,
        string $fallback
    ): string {
        if (
            ! is_string($value)
            || ! preg_match('/\A#[0-9a-fA-F]{6}\z/', $value)
        ) {
            return $fallback;
        }

        return strtolower($value);
    }

    private function darken(string $color): string
    {
        return sprintf(
            '#%02x%02x%02x',
            (int) round(hexdec(substr($color, 1, 2)) * 0.85),
            (int) round(hexdec(substr($color, 3, 2)) * 0.85),
            (int) round(hexdec(substr($color, 5, 2)) * 0.85)
        );
    }
}
