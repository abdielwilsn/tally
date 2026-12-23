<?php

use Illuminate\Support\Facades\Route;
use Modules\Transfers\Http\Controllers\TransferController;

Route::post('/transfers', [TransferController::class, 'store'])->name('transfers.store');

Route::get('/transfers/{transfer}', [TransferController::class, 'show'])
    ->whereUuid('transfer')
    ->name('transfers.show');
