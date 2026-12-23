<?php

namespace Database\Seeders;

use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Ledger\Actions\RecordOpeningBalance;
use App\Modules\Ledger\Enums\SystemAccount;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Wallets\Actions\CreateWallet;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Deliberately corrupts the financial records in three ways that get past
 * every database protection, so `php artisan ledger:reconcile` has
 * something to find:
 *
 *   1. A wallet balance edited by +5,000 kobo outside the ledger (the only
 *      column of a ledger account the triggers let change). The report
 *      shows recorded 50,000 against expected 45,000.
 *   2. A deposit posted to the ledger, balanced and with correct running
 *      balances, but with no deposits record or webhook event behind it.
 *   3. A balanced opening balance whose wallet entry carries a wrong
 *      balance_after (and a stored balance that agrees with the ledger).
 *
 * The damage cannot be undone: financial rows cannot be deleted. Use it on
 * demo data only, and `php artisan migrate:fresh --seed` to start over.
 * Never runs in production.
 */
class ReconciliationDiscrepancySeeder extends Seeder
{
    public function run(CreateCustomer $createCustomer, CreateWallet $createWallet, RecordOpeningBalance $recordOpeningBalance): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Refusing to corrupt financial records in production.');
        }

        $uniqueEmailSuffix = Str::lower(Str::random(6));
        $customer = $createCustomer->handle('Reconciliation Demo', "reconciliation-{$uniqueEmailSuffix}@example.test");

        DB::transaction(function () use ($createWallet, $recordOpeningBalance, $customer): void {
            $tamperedWallet = $createWallet->handle($customer);
            $recordOpeningBalance->handle($tamperedWallet->ledgerAccount->id, 45000);
            DB::table('ledger_accounts')->where('id', $tamperedWallet->ledgerAccount->id)->increment('balance', 5000);

            $unrecordedDepositWallet = $createWallet->handle($customer);
            $this->postOutsideTheApplication('deposit', 7500, SystemAccount::PaymentXClearing, $unrecordedDepositWallet);

            $brokenRunningBalanceWallet = $createWallet->handle($customer);
            $this->postOutsideTheApplication('opening_balance', 3000, SystemAccount::OpeningBalance, $brokenRunningBalanceWallet, balanceAfterError: 1000);

            $this->command->table(['Discrepancy', 'Wallet'], [
                ['Balance edited by +5,000 kobo outside the ledger', $tamperedWallet->id],
                ['Deposit with no deposits record or webhook event', $unrecordedDepositWallet->id],
                ['Entry with a balance_after 1,000 kobo too high', $brokenRunningBalanceWallet->id],
            ]);
        });

        $this->command->warn('Financial records now contain deliberate discrepancies. Run `php artisan ledger:reconcile` to see them.');
    }

    /**
     * A balanced ledger transaction written straight to the tables, the way a
     * buggy script or a manual SQL session might: correct debits, credits
     * and balances, but none of the records the application writes with it.
     */
    private function postOutsideTheApplication(string $transactionType, int $amount, SystemAccount $sourceSystemAccount, Wallet $destinationWallet, int $balanceAfterError = 0): void
    {
        $sourceAccount = LedgerAccount::findSystemAccount($sourceSystemAccount);
        $destinationAccount = $destinationWallet->ledgerAccount;
        $transactionId = (string) Str::uuid7();
        $now = now();

        DB::table('transactions')->insert(['id' => $transactionId, 'type' => $transactionType, 'amount' => $amount, 'created_at' => $now]);
        DB::table('ledger_entries')->insert([
            ['transaction_id' => $transactionId, 'ledger_account_id' => $sourceAccount->id, 'direction' => 'debit', 'amount' => $amount, 'balance_after' => $sourceAccount->balance - $amount, 'created_at' => $now],
            ['transaction_id' => $transactionId, 'ledger_account_id' => $destinationAccount->id, 'direction' => 'credit', 'amount' => $amount, 'balance_after' => $destinationAccount->balance + $amount + $balanceAfterError, 'created_at' => $now],
        ]);
        DB::table('ledger_accounts')->where('id', $sourceAccount->id)->decrement('balance', $amount);
        DB::table('ledger_accounts')->where('id', $destinationAccount->id)->increment('balance', $amount);
    }
}
