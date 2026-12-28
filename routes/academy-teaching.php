<?php

use App\Http\Controllers\AcademyTeachingController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/teaching')
    ->name('academy.teaching.')
    ->group(function () {
        Route::get(
            '/',
            [AcademyTeachingController::class, 'index']
        )->name('index');

        Route::post(
            '/sessions/{session}/submit',
            [AcademyTeachingController::class, 'submit']
        )->whereNumber('session')
            ->middleware('throttle:20,1')
            ->name('submit');

        Route::post(
            '/sessions/{session}/review',
            [AcademyTeachingController::class, 'review']
        )->whereNumber('session')
            ->middleware('throttle:20,1')
            ->name('review');
    });
