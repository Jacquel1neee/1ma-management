<?php

use App\Http\Controllers\AcademyStudentAttendanceController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/attendance')
    ->name('academy.attendance.')
    ->group(function () {
        Route::get(
            '/',
            [AcademyStudentAttendanceController::class, 'index']
        )->name('index');

        Route::get(
            '/sessions/{session}',
            [AcademyStudentAttendanceController::class, 'roster']
        )->whereNumber('session')
            ->name('roster');

        Route::post(
            '/sessions/{session}',
            [AcademyStudentAttendanceController::class, 'save']
        )->whereNumber('session')
            ->middleware('throttle:30,1')
            ->name('save');

        Route::post(
            '/policy',
            [AcademyStudentAttendanceController::class, 'policy']
        )->middleware('throttle:10,1')
            ->name('policy');
    });
