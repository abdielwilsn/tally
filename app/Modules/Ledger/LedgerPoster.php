<?php

namespace App\Modules\Ledger;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Ledger\Exceptions\InsufficientFunds;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Models\Transaction;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The only code that moves money.
 *
 * Every posting debits one account and credits another by the same amount,
 * records both entries with the resulting running balance, and updates the
 * stored balances. All of it happens inside the caller's database
 * transaction, so a failure at any step leaves no partial financial record.
 */
class LedgerPoster
{
    /**
     * Lock ledger accounts for the rest of the current transaction.
     *
     * Rows are locked in ascending id order. Two postings touching the same
     * accounts in opposite directions (A->B and B->A) therefore queue up
     * behind each other instead of deadlocking.
     *
     * @param  list<string>  $accountIds
     * @return array<string, LedgerAccount> keyed by account id
     */
    public function lockAccounts(array $accountIds): array
    {
        $this->assertInsideDatabaseTransaction();

        $accountIds = array_values(array_unique($accountIds));
        sort($accountIds);

        $lockedAccounts = LedgerAccount::query()
            ->whereKey($accountIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($lockedAccounts->count() !== count($accountIds)) {
            throw new LogicException('Cannot lock unknown ledger accounts.');
        }

        return $lockedAccounts->all();
    }

    /**
     * Post a balanced two-entry transaction.
     *
     * @throws InsufficientFunds when a customer wallet account would go negative
     */
    public function postTransaction(TransactionType $transactionType, int $amount, string $debitAccountId, string $creditAccountId): Transaction
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Ledger amounts must be positive integers in kobo.');
        }

        if ($debitAccountId === $creditAccountId) {
            throw new InvalidArgumentException('A transaction must move money between two different accounts.');
        }

        $lockedAccounts = $this->lockAccounts([$debitAccountId, $creditAccountId]);
        $debitAccount = $lockedAccounts[$debitAccountId];
        $creditAccount = $lockedAccounts[$creditAccountId];

        // Checked against the locked row, so no concurrent posting can spend the same funds.
        if ($debitAccount->isCustomerWallet() && $debitAccount->balance < $amount) {
            throw new InsufficientFunds;
        }

        $transaction = Transaction::query()->create([
            'type' => $transactionType,
            'amount' => $amount,
            'correlation_id' => Context::get('correlation_id'),
        ]);

        $this->recordEntryAndUpdateBalance($transaction, $debitAccount, EntryDirection::Debit, $amount);
        $this->recordEntryAndUpdateBalance($transaction, $creditAccount, EntryDirection::Credit, $amount);

        // Run the deferred "debits equal credits" check now rather than at COMMIT,
        // so an unbalanced posting fails here, inside the caller's code. Then
        // defer it again: IMMEDIATE would otherwise stay in force for the rest of
        // the database transaction and reject the next posting's header row
        // before its entries exist.
        DB::statement('SET CONSTRAINTS transactions_must_balance, ledger_entries_must_balance IMMEDIATE');
        DB::statement('SET CONSTRAINTS transactions_must_balance, ledger_entries_must_balance DEFERRED');

        return $transaction;
    }

    /**
     * Record one side of the transaction and move the account's balance.
     *
     * balance = credits - debits, for every account.
     */
    protected function recordEntryAndUpdateBalance(Transaction $transaction, LedgerAccount $account, EntryDirection $direction, int $amount): void
    {
        $balanceChange = $direction === EntryDirection::Credit ? $amount : -$amount;
        $expectedBalance = $account->balance + $balanceChange;

        // Relative update, so the non-negative CHECK constraint still protects the
        // stored balance even if a future change broke the locking above.
        $updatedAccountRow = DB::selectOne(
            'UPDATE ledger_accounts SET balance = balance + ?, updated_at = now() WHERE id = ? RETURNING balance',
            [$balanceChange, $account->id],
        );

        // With the row locked, nobody else can have moved the balance since we read it.
        if ((int) $updatedAccountRow->balance !== $expectedBalance) {
            throw new LogicException("Ledger account {$account->id} changed while it was locked.");
        }

        LedgerEntry::query()->create([
            'transaction_id' => $transaction->id,
            'ledger_account_id' => $account->id,
            'direction' => $direction,
            'amount' => $amount,
            'balance_after' => $expectedBalance,
        ]);

        $account->balance = $expectedBalance;
        $account->syncOriginalAttribute('balance');
    }

    private function assertInsideDatabaseTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Ledger postings must run inside a database transaction.');
        }
    }
}
