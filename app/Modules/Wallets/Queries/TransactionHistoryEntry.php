<?php

namespace App\Modules\Wallets\Queries;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Enums\TransactionType;
use Carbon\CarbonImmutable;

/**
 * One line of a wallet's statement: a ledger entry on the wallet's account
 * and the type of the transaction it belongs to.
 */
final readonly class TransactionHistoryEntry
{
    public function __construct(
        public int $id,
        public string $transactionId,
        public TransactionType $transactionType,
        public EntryDirection $direction,
        public int $amount,
        public int $balanceAfter,
        public string $currency,
        public CarbonImmutable $createdAt,
    ) {}
}
