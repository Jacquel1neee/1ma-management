<?php

use App\Http\Controllers\AcademyOwnershipController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureAcademySettingsEnabled::class,
    'auth',
])->group(function () {
    Route::get(
        '/academy/ownership',
        [AcademyOwnershipController::class, 'show']
    )->name('academy.ownership.show');

    Route::get(
        '/account/academy-invitations',
        [AcademyOwnershipController::class, 'inbox']
    )->name('academy.invitations.inbox');

    Route::post(
        '/academy/ownership/invite',
        [AcademyOwnershipController::class, 'invite']
    )->middleware('throttle:5,1')
        ->name('academy.ownership.invite');

    Route::post(
        '/academy/invitations/{invitation}/accept',
        [AcademyOwnershipController::class, 'accept']
    )->whereNumber('invitation')
        ->middleware('throttle:5,1')
        ->name('academy.invitations.accept');

    Route::post(
        '/academy/invitations/{invitation}/revoke',
        [AcademyOwnershipController::class, 'revokeInvitation']
    )->whereNumber('invitation')
        ->middleware('throttle:5,1')
        ->name('academy.invitations.revoke');

    Route::post(
        '/academy/ownership/relinquish',
        [AcademyOwnershipController::class, 'relinquish']
    )->middleware('throttle:5,1')
        ->name('academy.ownership.relinquish');

    Route::post(
        '/academy/developer-grants',
        [AcademyOwnershipController::class, 'grant']
    )->middleware('throttle:5,1')
        ->name('academy.developer-grants.create');

    Route::post(
        '/academy/developer-grants/{grant}/revoke',
        [AcademyOwnershipController::class, 'revokeGrant']
    )->whereNumber('grant')
        ->middleware('throttle:5,1')
        ->name('academy.developer-grants.revoke');
});
