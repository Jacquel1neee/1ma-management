<?php

use App\Http\Controllers\AcademyGradingController;
use App\Http\Controllers\AcademyGradingWorkflowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])
    ->prefix('academy/grading')
    ->name('academy.grading.')
    ->group(function () {
        Route::get(
            '/',
            [AcademyGradingController::class, 'index']
        )->name('index');

        Route::post(
            '/events',
            [AcademyGradingController::class, 'store']
        )->middleware('throttle:20,1')
            ->name('events.store');

        Route::post(
            '/events/{event}/rules',
            [AcademyGradingController::class, 'storeRule']
        )->whereNumber('event')
            ->middleware('throttle:30,1')
            ->name('rules.store');

        Route::post(
            '/events/{event}/publish',
            [AcademyGradingController::class, 'publish']
        )->whereNumber('event')
            ->middleware('throttle:15,1')
            ->name('events.publish');

        Route::post(
            '/events/{event}/close',
            [AcademyGradingController::class, 'close']
        )->whereNumber('event')
            ->middleware('throttle:15,1')
            ->name('events.close');
    });

Route::middleware(['auth'])
    ->prefix('academy/grading')
    ->name('academy.grading.')
    ->group(function () {
        $controller = AcademyGradingWorkflowController::class;

        Route::get('/parent', [$controller, 'parentPortal'])
            ->name('parent');

        Route::post('/parent/apply', [$controller, 'apply'])
            ->middleware('throttle:15,1')
            ->name('apply');

        Route::get('/review', [$controller, 'staff'])
            ->name('review');

        Route::post('/applications/{application}/assign', [$controller, 'assign'])
            ->whereNumber('application')
            ->middleware('throttle:20,1')
            ->name('assign');

        Route::post('/applications/{application}/review', [$controller, 'review'])
            ->whereNumber('application')
            ->middleware('throttle:20,1')
            ->name('decision');

        Route::post('/applications/{application}/result', [$controller, 'record'])
            ->whereNumber('application')
            ->middleware('throttle:20,1')
            ->name('result');

        Route::post('/applications/{application}/promote', [$controller, 'promote'])
            ->whereNumber('application')
            ->middleware('throttle:10,1')
            ->name('promote');
    });

Route::middleware(['auth'])
    ->prefix('academy/grading/parent')
    ->name('academy.grading.parent.')
    ->group(function () {
        $controller = AcademyGradingWorkflowController::class;

        Route::post(
            '/applications/{application}/payment',
            [$controller, 'submitPayment']
        )->whereNumber('application')
            ->middleware('throttle:10,1')
            ->name('payment');

        Route::post(
            '/notifications/{notification}/read',
            [$controller, 'readNotice']
        )->whereNumber('notification')
            ->middleware('throttle:60,1')
            ->name('notice.read');
    });
