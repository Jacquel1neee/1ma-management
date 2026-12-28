<?php

use App\Http\Controllers\AcademyOperationsController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/operations')
    ->name('academy.operations.')
    ->group(function () {
        Route::get(
            '/schedule',
            [AcademyOperationsController::class, 'schedule']
        )->name('schedule');

        Route::post(
            '/repeat',
            [AcademyOperationsController::class, 'repeat']
        )->middleware('throttle:10,1')
            ->name('repeat');

        Route::post(
            '/exceptions',
            [AcademyOperationsController::class, 'exception']
        )->middleware('throttle:10,1')
            ->name('exception');

        Route::post(
            '/closures',
            [AcademyOperationsController::class, 'closeDate']
        )->middleware('throttle:10,1')
            ->name('close');

        Route::post(
            '/closures/{closure}/reopen',
            [AcademyOperationsController::class, 'reopen']
        )->whereNumber('closure')
            ->middleware('throttle:10,1')
            ->name('reopen');

        Route::post(
            '/reschedule',
            [AcademyOperationsController::class, 'reschedule']
        )->middleware('throttle:20,1')
            ->name('reschedule');

        Route::get(
            '/payroll',
            [AcademyOperationsController::class, 'payroll']
        )->name('payroll');

        Route::post(
            '/payroll/settle',
            [AcademyOperationsController::class, 'settle']
        )->middleware('throttle:10,1')
            ->name('settle');

        Route::get(
            '/students/{student}/attendance',
            [AcademyOperationsController::class, 'history']
        )->whereNumber('student')
            ->name('history');
    });
