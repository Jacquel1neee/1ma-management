<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Services\AcademyDeveloperBusinessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AcademyDeveloperBusinessController extends Controller
{
    public function profile(
        Request $request,
        AcademyDeveloperBusinessService $business,
        int $organization
    ): JsonResponse {
        $profile = $business->run(
            $request,
            $organization,
            'academy.profile.read',
            fn (Organization $academy): array => [
                'id' => $academy->id,
                'name' => $academy->name,
                'slug' => $academy->slug,
                'locale' => $academy->locale,
                'timezone' => $academy->timezone,
                'currency' => $academy->currency,
            ]
        );

        return response()
            ->json(['academy' => $profile])
            ->header('Cache-Control', 'no-store, private');
    }
}
