<?php

use App\Http\Controllers\AcademyDeveloperBusinessController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
    'throttle:30,1',
])->prefix('developer/business')
    ->name('developer.business.')
    ->group(function () {
        Route::get(
            '/academies/{organization}/profile',
            [
                AcademyDeveloperBusinessController::class,
                'profile',
            ]
        )->whereNumber('organization')
            ->name('profile');
    });
