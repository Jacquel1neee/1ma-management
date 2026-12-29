<?php

use App\Http\Controllers\AcademyOperationsController;
use App\Http\Controllers\AcademyOutgoingBankAccessController;
use App\Http\Controllers\AcademyOutgoingPaymentController;
use App\Http\Controllers\AcademyOutgoingProofController;
use App\Http\Controllers\AcademyPaymentRetryAuthorizationController;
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

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->prefix('academy/operations/outgoing')
    ->name('academy.operations.outgoing.')
    ->group(function () {
        Route::get(
            '/',
            [AcademyOutgoingPaymentController::class, 'index']
        )->name('index');

        Route::post(
            '/create',
            [AcademyOutgoingPaymentController::class, 'create']
        )->middleware('throttle:10,1')->name('create');

        Route::post(
            '/submit',
            [AcademyOutgoingPaymentController::class, 'submit']
        )->middleware('throttle:10,1')->name('submit');

        Route::post(
            '/review',
            [AcademyOutgoingPaymentController::class, 'review']
        )->middleware('throttle:10,1')->name('review');
    });

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
    'throttle:20,1',
])->get(
    '/academy/operations/outgoing/proofs/{organizationId}/{submissionId}',
    AcademyOutgoingProofController::class
)->whereNumber([
    'organizationId',
    'submissionId',
])->name('academy.operations.outgoing.proof.download');

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
    'throttle:10,1',
])->post(
    '/academy/operations/outgoing/bank/reveal',
    AcademyOutgoingBankAccessController::class
)->name('academy.operations.outgoing.bank.reveal');

Route::post(
    '/academy/payments/retry/change',
    AcademyPaymentRetryAuthorizationController::class
)
    ->middleware([
        'auth',
        EnsureAcademySettingsEnabled::class,
        'throttle:10,1',
    ])
    ->name('academy.payments.retry.change');
