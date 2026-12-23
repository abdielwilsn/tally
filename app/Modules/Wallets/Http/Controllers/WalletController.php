<?php

namespace App\Modules\Wallets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Wallets\Actions\CreateWallet;
use App\Modules\Wallets\Http\Requests\StoreWalletRequest;
use App\Modules\Wallets\Http\Resources\WalletResource;
use App\Modules\Wallets\Models\Wallet;

class WalletController extends Controller
{
    /**
     * Create a wallet for an existing customer.
     *
     * Every wallet starts with a zero NGN balance. A customer may own several wallets.
     */
    public function store(StoreWalletRequest $request, CreateWallet $createWallet): WalletResource
    {
        /** @status 201 */
        return new WalletResource($createWallet->handle($request->customer()));
    }

    /**
     * Retrieve wallet details.
     *
     * Includes the current balance in kobo.
     */
    public function show(Wallet $wallet): WalletResource
    {
        return new WalletResource($wallet->load('ledgerAccount'));
    }
}
