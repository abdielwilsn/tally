<?php

namespace Modules\Wallets\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Wallets\Http\Resources\WalletBalanceResource;
use Modules\Wallets\Models\Wallet;

class WalletBalanceController extends Controller
{
    /**
     * Retrieve a wallet's current balance.
     */
    public function show(Wallet $wallet): WalletBalanceResource
    {
        return new WalletBalanceResource($wallet->load('ledgerAccount'));
    }
}
