<?php

namespace App\Modules\Wallets\Queries;

final readonly class TransactionHistoryPage
{
    /**
     * @param  list<TransactionHistoryEntry>  $entries  newest first
     * @param  string|null  $nextCursor  null on the last page
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor,
        public int $limit,
    ) {}
}
