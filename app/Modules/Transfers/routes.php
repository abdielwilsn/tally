<?php

use App\Modules\Transfers\Http\Controllers\TransferController;
use Illuminate\Support\Facades\Route;

Route::post('/transfers', [TransferController::class, 'store'])->name('transfers.store');

Route::get('/transfers/{transfer}', [TransferController::class, 'show'])
    ->whereUuid('transfer')
    ->name('transfers.show');
