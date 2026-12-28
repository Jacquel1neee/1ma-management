<?php

use App\Http\Controllers\AcademyMembershipController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/memberships')
    ->name('academy.memberships.')
    ->group(function () {
        Route::get(
            '/',
            [AcademyMembershipController::class, 'index']
        )->name('index');

        Route::post(
            '/change',
            [AcademyMembershipController::class, 'change']
        )->middleware('throttle:20,1')
            ->name('change');
    });
