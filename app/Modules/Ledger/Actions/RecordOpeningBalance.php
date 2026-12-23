<?php

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Enums\SystemAccount;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Ledger\LedgerPoster;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\Transaction;
use Illuminate\Support\Facades\DB;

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
