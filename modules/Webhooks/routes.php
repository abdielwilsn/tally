<?php

use Illuminate\Support\Facades\Route;
use Modules\Webhooks\Http\Controllers\PaymentXWebhookController;
use Modules\Webhooks\Http\Middleware\VerifyPaymentXSignature;

Route::post('/webhooks/paymentx', [PaymentXWebhookController::class, 'store'])
    ->middleware(VerifyPaymentXSignature::class)
    ->name('webhooks.paymentx');
