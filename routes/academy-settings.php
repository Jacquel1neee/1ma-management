<?php

use App\Http\Controllers\AcademySettingsController;
use App\Http\Controllers\AcademyStudentPrefixController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->group(function () {

    Route::post(
        '/academy/settings/student-prefix',
        [AcademyStudentPrefixController::class, 'update']
    )->middleware('throttle:5,1')
        ->name('academy.settings.student-prefix');

    Route::get(
        '/academy/settings',
        [AcademySettingsController::class, 'show']
    )->name('academy.settings.show');

    Route::post(
        '/academy/settings/profile',
        [AcademySettingsController::class, 'profile']
    )->middleware('throttle:10,1')
        ->name('academy.settings.profile');

    Route::post(
        '/academy/settings/branding',
        [AcademySettingsController::class, 'settings']
    )->middleware('throttle:10,1')
        ->name('academy.settings.branding');

    Route::post(
        '/academy/settings/logo/{variant}',
        [AcademySettingsController::class, 'upload']
    )->whereIn('variant', ['light', 'dark'])
        ->middleware('throttle:5,1')
        ->name('academy.settings.logo');

    Route::delete(
        '/academy/settings/logo/{variant}',
        [AcademySettingsController::class, 'removeLogo']
    )->whereIn('variant', ['light', 'dark'])
        ->middleware('throttle:5,1')
        ->name('academy.settings.logo.remove');

    Route::get(
        '/academy/branding/{organization}/{variant}',
        [AcademySettingsController::class, 'logo']
    )->whereNumber('organization')
        ->whereIn('variant', ['light', 'dark'])
        ->name('academy.branding.logo');
});
