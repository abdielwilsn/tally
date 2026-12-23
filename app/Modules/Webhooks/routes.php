<?php

use App\Modules\Webhooks\Http\Controllers\PaymentXWebhookController;
use App\Modules\Webhooks\Http\Middleware\VerifyPaymentXSignature;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/paymentx', [PaymentXWebhookController::class, 'store'])
    ->middleware(VerifyPaymentXSignature::class)
    ->name('webhooks.paymentx');
