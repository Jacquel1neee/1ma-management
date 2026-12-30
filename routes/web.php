<?php

use App\Http\Controllers\AcademyNotificationController;
use App\Http\Controllers\AcademyPayerController;
use App\Http\Controllers\Auth\ForcePasswordChangeController;
use App\Http\Controllers\Auth\OrganizationSwitchController;
use App\Http\Controllers\Auth\RoleSwitchController;
use App\Http\Controllers\Management\AcademyDashboardController;
use App\Http\Controllers\Management\FamilyController;
use App\Http\Controllers\Management\StaffController;
use App\Http\Controllers\Management\StaffCreationController;
use App\Http\Controllers\Management\StaffManagementController;
use App\Http\Controllers\Management\StaffPasswordController;
use App\Http\Controllers\Management\StaffPermissionController;
use App\Http\Controllers\Management\StaffRoleController;
use App\Http\Controllers\Management\StudentController;
use App\Http\Controllers\PlatformContextController;
use App\Http\Middleware\EnsureStaffRole;
use App\Services\AcademyInvitationService;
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

        $invitations = app(
            AcademyInvitationService::class
        );

        if (
            ! request()->boolean('skip_invitations')
            && $invitations->canViewInbox(request())
            && $invitations->pendingFor($user)->exists()
        ) {
            return redirect()->route(
                'academy.invitations.inbox'
            );
        }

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

            Route::get(
                '/',
                AcademyDashboardController::class
            )->name('dashboard');

            Route::get('/students', [StudentController::class, 'index'])->name('students.index');

            Route::get('/students/create', [StudentController::class, 'create'])->name('students.create');

            Route::post('/students', [StudentController::class, 'store'])->middleware('throttle:20,1')->name('students.store');

            Route::get('/students/{student}/edit', [StudentController::class, 'edit'])->whereNumber('student')->name('students.edit');

            Route::patch('/students/{student}', [StudentController::class, 'update'])->whereNumber('student')->middleware('throttle:20,1')->name('students.update');

            Route::patch('/students/{student}/status', [StudentController::class, 'status'])->whereNumber('student')->middleware('throttle:20,1')->name('students.status');

            Route::get('/students/{student}/family', [FamilyController::class, 'index'])->whereNumber('student')->name('students.family.index');

            Route::post('/students/{student}/family', [FamilyController::class, 'store'])->whereNumber('student')->middleware('throttle:20,1')->name('students.family.store');

            Route::patch('/students/{student}/family/{guardian}', [FamilyController::class, 'update'])->whereNumber(['student', 'guardian'])->middleware('throttle:20,1')->name('students.family.update');

            Route::delete('/students/{student}/family/{guardian}', [FamilyController::class, 'destroy'])->whereNumber(['student', 'guardian'])->middleware('throttle:20,1')->name('students.family.destroy');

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

                $memberDashboard = app(
                    \App\Services\AcademyMemberDashboard::class
                )->read(request());

                return response()
                    ->view('member.dashboard', [
                        'memberDashboard' => $memberDashboard,
                    ])
                    ->header('Cache-Control', 'private, no-store');

            })->name('dashboard');

        });

});

// Step 9.6B: Organization context and switching.
Route::middleware(['auth'])
    ->prefix('organizations')
    ->name('organizations.')
    ->group(function () {
        Route::get(
            '/',
            [OrganizationSwitchController::class, 'index']
        )->name('index');

        Route::post(
            '/switch',
            [OrganizationSwitchController::class, 'store']
        )->name('switch');
    });

// Independent technical platform context.
Route::middleware(['auth'])
    ->prefix('platform')
    ->name('platform.')
    ->group(function () {
        Route::post(
            '/enter',
            [PlatformContextController::class, 'enter']
        )->middleware('throttle:5,1')->name('enter');

        Route::get(
            '/dashboard',
            [PlatformContextController::class, 'dashboard']
        )->name('dashboard');

        Route::post(
            '/leave',
            [PlatformContextController::class, 'leave']
        )->middleware('throttle:5,1')->name('leave');
    });

// Academy settings remain unavailable until tenant authorization
// has passed the production cutover checkpoint.
require __DIR__.'/academy-settings.php';

require __DIR__.'/academy-ownership.php';

require __DIR__.'/developer-business.php';

require __DIR__.'/academy-coaching.php';

require __DIR__.'/academy-teaching.php';

require __DIR__.'/academy-attendance.php';

require __DIR__.'/academy-operations.php';

require __DIR__.'/bank-accounts.php';

require __DIR__.'/academy-memberships.php';

require __DIR__.'/academy-payment-proofs.php';

require __DIR__.'/academy-payments.php';

require __DIR__.'/academy-payer.php';

Route::middleware(['auth'])->group(function () {
    Route::get(
        '/academy/notifications',
        [AcademyNotificationController::class, 'index']
    )->name('academy.notifications.index');

    Route::post(
        '/academy/notifications/read-all',
        [AcademyNotificationController::class, 'readAll']
    )->middleware('throttle:30,1')
        ->name('academy.notifications.read-all');

    Route::post(
        '/academy/notifications/{notification}/read',
        [AcademyNotificationController::class, 'read']
    )->whereNumber('notification')
        ->middleware('throttle:60,1')
        ->name('academy.notifications.read');
});

Route::middleware(['auth'])->group(function () {
    Route::get(
        '/academy/payer/notifications',
        [AcademyPayerController::class, 'notifications']
    )->name('academy.payer.notifications.index');

    Route::post(
        '/academy/payer/notifications/read-all',
        [AcademyPayerController::class, 'readAllNotifications']
    )->middleware('throttle:30,1')
        ->name('academy.payer.notifications.read-all');

    Route::post(
        '/academy/payer/notifications/{notification}/read',
        [AcademyPayerController::class, 'readNotification']
    )->whereNumber('notification')
        ->middleware('throttle:60,1')
        ->name('academy.payer.notifications.read');
});

require __DIR__.'/academy-grading.php';

require __DIR__.'/academy-competitions.php';

require __DIR__.'/academy-equipment.php';
