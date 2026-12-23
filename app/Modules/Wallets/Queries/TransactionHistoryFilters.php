<?php

namespace App\Modules\Wallets\Queries;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Enums\TransactionType;
use Carbon\CarbonImmutable;

/**
 * Validated criteria for one page of a wallet's transaction history.
 * Every bound is inclusive; null means "not filtered".
 */
final readonly class TransactionHistoryFilters
{
    public function __construct(
        public ?EntryDirection $direction = null,
        public ?TransactionType $transactionType = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
        public ?int $minAmount = null,
        public ?int $maxAmount = null,
        public int $limit = 20,
        public ?int $beforeEntryId = null,
    ) {}
}
