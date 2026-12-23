<?php

namespace Modules\Ledger\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Ledger\Enums\SystemAccount;
use Modules\Ledger\Enums\TransactionType;
use Modules\Ledger\LedgerPoster;
use Modules\Ledger\Models\LedgerAccount;
use Modules\Ledger\Models\Transaction;

class RecordOpeningBalance
{
    public function __construct(private LedgerPoster $ledgerPoster) {}

    /**
     * Fund an account from the opening-balance system account.
     *
     * Used for seed data, test fixtures and migrating balances from another
     * system; customer-facing money only enters through deposits.
     */
    public function handle(string $ledgerAccountId, int $amount): Transaction
    {
        return DB::transaction(fn (): Transaction => $this->ledgerPoster->postTransaction(
            TransactionType::OpeningBalance,
            $amount,
            debitAccountId: LedgerAccount::findSystemAccount(SystemAccount::OpeningBalance)->id,
            creditAccountId: $ledgerAccountId,
        ));
    }
}
