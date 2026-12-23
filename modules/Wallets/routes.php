<?php

use Illuminate\Support\Facades\Route;
use Modules\Wallets\Http\Controllers\WalletBalanceController;
use Modules\Wallets\Http\Controllers\WalletController;
use Modules\Wallets\Http\Controllers\WalletTransactionController;

Route::post('/wallets', [WalletController::class, 'store'])->name('wallets.store');

// whereUuid: a malformed id is a 404, never a PostgreSQL uuid cast error.
Route::get('/wallets/{wallet}', [WalletController::class, 'show'])
    ->whereUuid('wallet')
    ->name('wallets.show');

Route::get('/wallets/{wallet}/balance', [WalletBalanceController::class, 'show'])
    ->whereUuid('wallet')
    ->name('wallets.balance.show');

Route::get('/wallets/{wallet}/transactions', [WalletTransactionController::class, 'index'])
    ->whereUuid('wallet')
    ->name('wallets.transactions.index');
