<?php

namespace App\Modules\Wallets\Actions;

use App\Modules\Customers\Models\Customer;
use App\Modules\Ledger\Actions\OpenWalletAccount;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;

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
