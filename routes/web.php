<?php

use App\Http\Controllers\Auth\ForcePasswordChangeController;
use App\Http\Controllers\Auth\RoleSwitchController;
use App\Http\Controllers\Management\StaffController;
use App\Http\Controllers\Management\StaffCreationController;
use App\Http\Controllers\Management\StaffManagementController;
use App\Http\Controllers\Management\StaffPasswordController;
use App\Http\Controllers\Management\StaffPermissionController;
use App\Http\Controllers\Management\StaffRoleController;
use App\Http\Middleware\EnsureStaffRole;
use App\Services\ActiveRoleAuthorization;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('auth')->group(function () {

    Route::get('/account/select-role', function () {
        return response()
            ->view('auth.select-role')
            ->header('Cache-Control', 'no-store, private');
    })->name('account.role.select');

    Route::get(
        '/account/roles',
        [RoleSwitchController::class, 'index']
    )->name('account.roles');

    Route::post(
        '/account/switch-role',
        [RoleSwitchController::class, 'update']
    )->middleware('throttle:5,1')
        ->block(10, 10)
        ->name('account.role.switch');

    Route::get(
        '/account/change-password',
        [ForcePasswordChangeController::class, 'show']
    )->name('password.force.show');

    Route::post(
        '/account/change-password',
        [ForcePasswordChangeController::class, 'update']
    )->middleware('throttle:5,1')
        ->name('password.force.update');

    Route::get('/dashboard', function () {

        $user = auth()->user();

        if (app(ActiveRoleAuthorization::class)->isStaff($user) && $user->can('dashboard.view')) {
            return redirect()->route('admin.dashboard');
        }

        if (app(ActiveRoleAuthorization::class)->portal($user) === 'member') {
            return redirect()->route('member.dashboard');
        }

        return view('dashboard');

    })->name('dashboard');

    Route::prefix('admin')
        ->name('admin.')
        ->middleware([EnsureStaffRole::class, 'can:dashboard.view'])
        ->group(function () {

            Route::view(
                '/',
                'management.dashboard'
            )->name('dashboard');

            Route::get(
                '/staff',
                [StaffController::class, 'index']
            )->name('staff.index');

            Route::get('/staff/create', [
                StaffCreationController::class,
                'create',
            ])->name('staff.create');

            Route::post('/staff', [
                StaffCreationController::class,
                'store',
            ])->middleware('throttle:10,1')
                ->name('staff.store');

            Route::get('/staff/{staff}/edit', [
                StaffManagementController::class,
                'edit',
            ])->whereNumber('staff')->name('staff.edit');

            Route::patch('/staff/{staff}', [
                StaffManagementController::class,
                'update',
            ])->whereNumber('staff')
                ->middleware('throttle:10,1')
                ->name('staff.update');

            Route::patch('/staff/{staff}/status', [
                StaffManagementController::class,
                'status',
            ])->whereNumber('staff')
                ->middleware('throttle:10,1')
                ->name('staff.status');

            Route::get('/staff/{staff}/permissions', [
                StaffPermissionController::class,
                'index',
            ])->whereNumber('staff')
                ->name('staff.permissions');

            Route::patch('/staff/{staff}/permissions', [
                StaffPermissionController::class,
                'update',
            ])->whereNumber('staff')
                ->middleware('throttle:30,1')
                ->name('staff.permissions.update');

            Route::patch('/staff/{staff}/roles', [
                StaffRoleController::class,
                'update',
            ])->whereNumber('staff')
                ->middleware('throttle:10,1')
                ->name('staff.roles.update');

            Route::post('/staff/{staff}/reset-password', [
                StaffPasswordController::class,
                'reset',
            ])->whereNumber('staff')
                ->middleware('throttle:5,1')
                ->name('staff.password.reset');

        });

    Route::prefix('member')
        ->name('member.')
        ->group(function () {

            Route::get('/', function () {

                abort_unless(
                    app(ActiveRoleAuthorization::class)->portal(auth()->user()) === 'member',
                    403
                );

                return view('member.dashboard');

            })->name('dashboard');

        });

});
