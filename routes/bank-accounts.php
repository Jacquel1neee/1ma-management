<?php

use App\Http\Controllers\ReceivingBankAccountController;
use App\Http\Middleware\EnsureAcademySettingsEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', EnsureAcademySettingsEnabled::class])->group(function () {
    Route::get('/settings/bank-accounts/{scope}', [ReceivingBankAccountController::class, 'show'])->whereIn('scope', ['personal', 'academy'])->name('bank.accounts.show');
    Route::post('/settings/bank-accounts/{scope}', [ReceivingBankAccountController::class, 'change'])->whereIn('scope', ['personal', 'academy'])->middleware('throttle:10,1')->name('bank.accounts.change');
});
