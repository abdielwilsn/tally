<?php

namespace Database\Seeders;

use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Models\Customer;
use App\Modules\Ledger\Actions\RecordOpeningBalance;
use App\Modules\Wallets\Actions\CreateWallet;
use Illuminate\Database\Seeder;

/**
 * Two customers with wallets for trying the API by hand.
 *
 * Everything goes through the same actions the API uses, and balances are
 * funded with opening-balance ledger transactions, so the seeded data
 * reconciles exactly like real data.
 */
class DemoWalletsSeeder extends Seeder
{
    /**
     * Demo customers and the opening balance of each of their wallets, in kobo.
     *
     * @var array<string, array{name: string, wallets: list<int>}>
     */
    private const array CUSTOMERS = [
        'ada@example.test' => ['name' => 'Ada Obi', 'wallets' => [10_000_000, 2_500_000]],
        'bola@example.test' => ['name' => 'Bola Ade', 'wallets' => [500_000]],
    ];

    public function run(CreateCustomer $createCustomer, CreateWallet $createWallet, RecordOpeningBalance $recordOpeningBalance): void
    {
        $createdWalletRows = [];

        foreach (self::CUSTOMERS as $email => $customerDefinition) {
            if (Customer::query()->where('email', $email)->exists()) {
                $this->command->warn("{$email} already exists; skipping. Run `php artisan migrate:fresh --seed` for a clean set.");

                continue;
            }

            $customer = $createCustomer->handle($customerDefinition['name'], $email);

            foreach ($customerDefinition['wallets'] as $openingBalance) {
                $wallet = $createWallet->handle($customer);
                $recordOpeningBalance->handle($wallet->ledgerAccount->id, $openingBalance);

                $createdWalletRows[] = [$customer->name, $customer->id, $wallet->id, number_format($openingBalance).' kobo'];
            }
        }

        if ($createdWalletRows !== []) {
            $this->command->table(['Customer', 'Customer ID', 'Wallet ID', 'Balance'], $createdWalletRows);
        }
    }
}
