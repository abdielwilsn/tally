<?php

use App\Modules\Deposits\Http\Controllers\PaymentXWebhookController;
use App\Modules\Deposits\Http\Middleware\VerifyPaymentXSignature;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/paymentx', [PaymentXWebhookController::class, 'store'])
    ->middleware(VerifyPaymentXSignature::class)
    ->name('webhooks.paymentx');
