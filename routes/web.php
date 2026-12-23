<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('auth')->group(function () {

    Route::get('/dashboard', function () {

        $user = auth()->user();

        if ($user->can('dashboard.view')) {
            return redirect()->route('admin.dashboard');
        }

        if ($user->hasAnyRole([
            'parent',
            'student',
            'customer',
        ])) {
            return redirect()->route('member.dashboard');
        }

        return view('dashboard');

    })->name('dashboard');

    Route::prefix('admin')
        ->name('admin.')
        ->middleware('can:dashboard.view')
        ->group(function () {

            Route::view(
                '/',
                'management.dashboard'
            )->name('dashboard');

        });

    Route::prefix('member')
        ->name('member.')
        ->group(function () {

            Route::get('/', function () {

                abort_unless(
                    auth()->user()->hasAnyRole([
                        'parent',
                        'student',
                        'customer',
                    ]),
                    403
                );

                return view('member.dashboard');

            })->name('dashboard');

        });

});
