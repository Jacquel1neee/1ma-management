<?php

use App\Http\Controllers\AcademyPaymentProofController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:20,1'])
    ->get(
        '/academy/payment-proofs/{organizationId}/{submissionId}',
        AcademyPaymentProofController::class
    )
    ->whereNumber('organizationId')
    ->whereNumber('submissionId')
    ->name('academy.payments.proof.download');
