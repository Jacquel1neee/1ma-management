<?php

use App\Http\Controllers\AcademyPayerController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/payer')
    ->name('academy.payer.')
    ->group(function () {
        Route::get('/payments', [
            AcademyPayerController::class,
            'index',
        ])->name('index');

        Route::post('/bank-details', [
            AcademyPayerController::class,
            'bankDetails',
        ])->middleware('throttle:5,1')
            ->name('bank-details');

        Route::post('/payments', [
            AcademyPayerController::class,
            'submit',
        ])->middleware('throttle:10,1')
            ->name('submit');
    });
