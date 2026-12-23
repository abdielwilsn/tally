<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Customers\Models\Customer;
use Modules\Ledger\Actions\OpenWalletAccount;
use Modules\Ledger\Actions\RecordOpeningBalance;
use Modules\Wallets\Models\Wallet;

/**
 * @extends Factory<Wallet>
 */
class WalletFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
        ];
    }

    /**
     * Every wallet gets its ledger account, exactly as CreateWallet does.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Wallet $wallet): void {
            $wallet->setRelation('ledgerAccount', app(OpenWalletAccount::class)->handle($wallet->id));
        });
    }

    /**
     * Fund the wallet with an opening balance, posted through the ledger so
     * the entries, balance and running balance are all consistent.
     */
    public function withBalance(int $balanceInKobo): static
    {
        return $this->afterCreating(function (Wallet $wallet) use ($balanceInKobo): void {
            app(RecordOpeningBalance::class)->handle($wallet->ledgerAccount->id, $balanceInKobo);
            $wallet->ledgerAccount->refresh();
        });
    }
}
