<?php

namespace Modules\Wallets\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Ledger\Actions\OpenWalletAccount;
use Modules\Wallets\Models\Wallet;

class CreateWallet
{
    public function __construct(private OpenWalletAccount $openWalletAccount) {}

    /**
     * Create a zero-balance NGN wallet for the customer.
     *
     * The wallet and its ledger account are created atomically: a wallet can
     * never exist without the account that holds its funds.
     */
    public function handle(Customer $customer): Wallet
    {
        return DB::transaction(function () use ($customer): Wallet {
            $wallet = Wallet::query()->create(['customer_id' => $customer->id]);

            $wallet->setRelation('ledgerAccount', $this->openWalletAccount->handle($wallet->id));

            return $wallet;
        });
    }
}
