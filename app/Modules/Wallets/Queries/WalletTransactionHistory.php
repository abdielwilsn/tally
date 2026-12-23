<?php

namespace App\Modules\Wallets\Queries;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Wallets\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reads one page of a wallet's transaction history from the ledger.
 *
 * Ordered by entry ID, newest first. For one account, entry IDs are
 * assigned while the account's row lock is held, so this is exactly the
 * order in which balance_after was computed; unlike created_at it does not
 * depend on any server's clock, and it is unique, so the order is fully
 * deterministic. Pagination is keyset ("entries before this ID"), which
 * costs the same on every page and never repeats or skips a row when new
 * transactions arrive between requests.
 */
class WalletTransactionHistory
{
    public function page(Wallet $wallet, TransactionHistoryFilters $filters): TransactionHistoryPage
    {
        // One extra row tells us whether another page follows, without a COUNT.
        $rows = $this->query($wallet, $filters)->limit($filters->limit + 1)->get();

        $entries = $rows->take($filters->limit)->map(fn (object $row): TransactionHistoryEntry => new TransactionHistoryEntry(
            id: (int) $row->id,
            transactionId: (string) $row->transaction_id,
            transactionType: TransactionType::from((string) $row->transaction_type),
            direction: EntryDirection::from((string) $row->direction),
            amount: (int) $row->amount,
            balanceAfter: (int) $row->balance_after,
            currency: (string) $row->currency,
            createdAt: CarbonImmutable::parse((string) $row->created_at),
        ));

        $lastEntry = $entries->last();

        return new TransactionHistoryPage(
            entries: array_values($entries->all()),
            nextCursor: $rows->count() > $filters->limit && $lastEntry !== null ? TransactionHistoryCursor::encode($lastEntry->id) : null,
            limit: $filters->limit,
        );
    }

    /**
     * The history query, before its LIMIT. Public so the performance
     * exercise can EXPLAIN exactly what the endpoint runs.
     */
    public function query(Wallet $wallet, TransactionHistoryFilters $filters): Builder
    {
        return DB::table('ledger_entries')
            ->join('transactions', 'transactions.id', '=', 'ledger_entries.transaction_id')
            ->where('ledger_entries.ledger_account_id', $wallet->ledgerAccount->id)
            ->when($filters->direction, fn (Builder $query, EntryDirection $direction) => $query->where('ledger_entries.direction', $direction->value))
            ->when($filters->transactionType, fn (Builder $query, TransactionType $type) => $query->where('transactions.type', $type->value))
            ->when($filters->from, fn (Builder $query, CarbonImmutable $from) => $query->where('ledger_entries.created_at', '>=', $this->timestamp($from)))
            ->when($filters->to, fn (Builder $query, CarbonImmutable $to) => $query->where('ledger_entries.created_at', '<=', $this->timestamp($to)))
            ->when($filters->minAmount, fn (Builder $query, int $minAmount) => $query->where('ledger_entries.amount', '>=', $minAmount))
            ->when($filters->maxAmount, fn (Builder $query, int $maxAmount) => $query->where('ledger_entries.amount', '<=', $maxAmount))
            ->when($filters->beforeEntryId, fn (Builder $query, int $beforeEntryId) => $query->where('ledger_entries.id', '<', $beforeEntryId))
            ->orderByDesc('ledger_entries.id')
            ->select([
                'ledger_entries.id',
                'ledger_entries.transaction_id',
                'transactions.type as transaction_type',
                'ledger_entries.direction',
                'ledger_entries.amount',
                'ledger_entries.balance_after',
                'transactions.currency',
                'ledger_entries.created_at',
            ]);
    }

    /**
     * Laravel's default date binding drops the UTC offset and microseconds;
     * spell both out so "2026-12-11T01:00:00+01:00" means what it says.
     */
    private function timestamp(CarbonImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.uP');
    }
}
