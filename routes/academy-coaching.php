<?php

use App\Http\Controllers\AcademyCoachingController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/coaching')
    ->name('academy.coaching.')
    ->group(function () {
        Route::get(
            '/',
            [AcademyCoachingController::class, 'index']
        )->name('index');

        Route::post(
            '/coaches',
            [AcademyCoachingController::class, 'saveCoach']
        )->middleware('throttle:20,1')
            ->name('coaches.save');

        Route::post(
            '/sessions',
            [AcademyCoachingController::class, 'schedule']
        )->middleware('throttle:20,1')
            ->name('sessions.create');

        Route::post(
            '/sessions/{session}/cancel',
            [AcademyCoachingController::class, 'cancel']
        )->whereNumber('session')
            ->middleware('throttle:20,1')
            ->name('sessions.cancel');
    });
