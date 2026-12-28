<?php

use App\Http\Controllers\AcademyPaymentAuthorizationController;
use App\Http\Controllers\AcademyPaymentController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/payments')
    ->name('academy.payments.')
    ->group(function () {

        Route::get('/authorizations', [
            AcademyPaymentAuthorizationController::class,
            'index',
        ])->name('authorizations.index');

        Route::post('/authorizations/change', [
            AcademyPaymentAuthorizationController::class,
            'change',
        ])->middleware('throttle:10,1')
            ->name('authorizations.change');

        Route::get('/', [
            AcademyPaymentController::class,
            'index',
        ])->name('index');

        Route::post('/review', [
            AcademyPaymentController::class,
            'review',
        ])->middleware('throttle:20,1')
            ->name('review');
    });
