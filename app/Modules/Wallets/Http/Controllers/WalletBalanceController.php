<?php

namespace App\Modules\Wallets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Wallets\Http\Resources\WalletBalanceResource;
use App\Modules\Wallets\Models\Wallet;
use Dedoc\Scramble\Attributes\Group;

#[Group('Wallet')]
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
