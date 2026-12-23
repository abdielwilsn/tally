<?php

use Illuminate\Support\Facades\Route;
use Modules\Customers\Http\Controllers\CustomerController;

Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
