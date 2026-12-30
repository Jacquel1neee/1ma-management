<?php

use App\Http\Controllers\AcademyCompetitionController;
use App\Http\Controllers\AcademyCompetitionHistoryController;
use App\Http\Controllers\AcademyCompetitionPaymentController;
use App\Http\Controllers\AcademyCompetitionTeamController;
use App\Http\Controllers\AcademyCompetitionWorkflowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])
    ->prefix('academy/competitions')
    ->name('academy.competitions.')
    ->group(function () {
        $controller = AcademyCompetitionController::class;

        Route::get('/', [$controller, 'index'])
            ->name('index');

        Route::post('/events', [$controller, 'store'])
            ->middleware('throttle:20,1')
            ->name('store');

        Route::post(
            '/events/{competition}/divisions',
            [$controller, 'division']
        )
            ->whereNumber('competition')
            ->middleware('throttle:30,1')
            ->name('division');

        Route::post(
            '/events/{competition}/publish',
            [$controller, 'publish']
        )
            ->whereNumber('competition')
            ->middleware('throttle:15,1')
            ->name('publish');

        Route::post(
            '/events/{competition}/close',
            [$controller, 'close']
        )
            ->whereNumber('competition')
            ->middleware('throttle:15,1')
            ->name('close');
    });

Route::middleware(['auth'])
    ->prefix('academy/competitions')
    ->name('academy.competitions.')
    ->group(function () {
        $controller = AcademyCompetitionWorkflowController::class;

        Route::get('/parent', [$controller, 'parentPortal'])
            ->name('parent');

        Route::post('/parent/apply', [$controller, 'apply'])
            ->middleware('throttle:15,1')
            ->name('apply');

        Route::get('/review', [$controller, 'staff'])
            ->name('review');

        Route::post(
            '/registrations/{registration}/assign',
            [$controller, 'assign']
        )
            ->whereNumber('registration')
            ->middleware('throttle:20,1')
            ->name('assign');

        Route::post(
            '/registrations/{registration}/review',
            [$controller, 'review']
        )
            ->whereNumber('registration')
            ->middleware('throttle:20,1')
            ->name('decision');

        Route::post(
            '/registrations/{registration}/result',
            [$controller, 'result']
        )
            ->whereNumber('registration')
            ->middleware('throttle:15,1')
            ->name('result');
    });

Route::middleware(['auth'])
    ->prefix('academy/competitions/teams')
    ->name('academy.competitions.teams.')
    ->group(function () {
        $controller = AcademyCompetitionTeamController::class;

        Route::get('/', [$controller, 'index'])->name('index');

        Route::get('/parent', [$controller, 'parentPortal'])
            ->name('parent');

        Route::post('/', [$controller, 'store'])
            ->middleware('throttle:20,1')
            ->name('store');

        foreach ([
            'invite',
            'remove',
            'respond',
            'lock',
            'issue',
            'result',
        ] as $action) {
            Route::post('/{team}/'.$action, [$controller, $action])
                ->whereNumber('team')
                ->middleware('throttle:20,1')
                ->name($action);
        }
    });

Route::middleware(['auth'])
    ->prefix('academy/competitions/parent/payments')
    ->name('academy.competitions.payments.')
    ->group(function () {
        $controller = AcademyCompetitionPaymentController::class;

        Route::get('/', [$controller, 'index'])
            ->name('index');

        Route::post('/{invoice}/submit', [$controller, 'submit'])
            ->whereNumber('invoice')
            ->middleware('throttle:10,1')
            ->name('submit');

        Route::post(
            '/notifications/{source}/{notification}/read',
            [$controller, 'read']
        )
            ->whereIn('source', ['individual', 'team', 'billing'])
            ->whereNumber('notification')
            ->middleware('throttle:60,1')
            ->name('read');
    });

Route::middleware(['auth'])
    ->get(
        '/academy/competitions/history',
        [
            AcademyCompetitionHistoryController::class,
            'index',
        ]
    )
    ->name('academy.competitions.history');
