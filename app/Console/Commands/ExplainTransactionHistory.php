<?php

namespace App\Console\Commands;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Wallets\Models\Wallet;
use App\Modules\Wallets\Queries\TransactionHistoryFilters;
use App\Modules\Wallets\Queries\WalletTransactionHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Runs EXPLAIN (ANALYZE, BUFFERS) on the exact query the transaction history
 * endpoint builds, for a fixed set of representative requests, and reports
 * the median execution time of several warm runs.
 *
 * With --save, the full text plans are written to docs/performance/{label}/
 * so the before and after plans can be compared side by side.
 */
class ExplainTransactionHistory extends Command
{
    protected $signature = 'perf:explain-history
        {--runs=5 : Timed runs per case; the median is reported}
        {--save= : Write the text plans to docs/performance/<label>/}';

    protected $description = 'EXPLAIN ANALYZE the transaction history query for representative requests';

    public function handle(WalletTransactionHistory $history): int
    {
        [$busyWallet, $busyEntries] = $this->walletByActivity(busiest: true);
        [$typicalWallet, $typicalEntries] = $this->walletByActivity(busiest: false);

        if ($busyWallet === null || $typicalWallet === null) {
            $this->error('No wallet history found. Run perf:seed-history first.');

            return self::FAILURE;
        }

        // Fresh statistics and visibility map, so the plans reflect the schema rather than stale estimates.
        DB::statement('VACUUM (ANALYZE) ledger_entries');
        DB::statement('VACUUM (ANALYZE) transactions');

        $this->info(sprintf('Busy wallet %s has %s entries; typical wallet %s has %s.', $busyWallet->id, number_format($busyEntries), $typicalWallet->id, number_format($typicalEntries)));

        $label = $this->option('save');
        $runs = max(1, (int) $this->option('runs'));
        $rows = [];

        foreach ($this->cases($busyWallet, $typicalWallet) as $key => [$description, $wallet, $filters]) {
            $sql = $history->query($wallet, $filters)->limit($filters->limit + 1)->toRawSql();

            // One untimed run to warm the cache, then the timed runs.
            $this->explain($sql);
            $timings = collect(range(1, $runs))->map(fn (): array => $this->explain($sql));
            $median = $timings->sortBy('executionMs')->values()[intdiv($runs, 2)];

            $rows[] = [$key, $description, sprintf('%.3f', $median['executionMs']), number_format($median['buffers']), $median['rows'], $median['topNodes']];

            if (is_string($label) && $label !== '') {
                $plan = collect(DB::select("EXPLAIN (ANALYZE, BUFFERS) {$sql}"))->pluck('QUERY PLAN')->implode("\n");
                File::ensureDirectoryExists(base_path("docs/performance/{$label}"));
                File::put(base_path("docs/performance/{$label}/{$key}.txt"), "-- {$description}\n{$sql};\n\n{$plan}\n");
            }
        }

        $this->table(['Case', 'Request', 'Median ms', 'Buffers', 'Rows', 'Plan'], $rows);

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{string, Wallet, TransactionHistoryFilters}>
     */
    private function cases(Wallet $busyWallet, Wallet $typicalWallet): array
    {
        $deepCursor = (int) DB::table('ledger_entries')
            ->where('ledger_account_id', $busyWallet->ledgerAccount->id)
            ->orderByDesc('id')
            ->offset(intdiv($this->entryCount($busyWallet), 2))
            ->value('id');
        // Leaves fewer than a page of older entries, so the query must reach the wallet's oldest one.
        $lastPageCursor = (int) DB::table('ledger_entries')
            ->where('ledger_account_id', $typicalWallet->ledgerAccount->id)
            ->orderBy('id')
            ->offset(10)
            ->value('id');
        $monthStart = now()->utc()->subMonths(6)->startOfMonth();
        $oldMonthStart = now()->utc()->subMonths(11)->startOfMonth();

        return [
            '1-first-page' => ['busy wallet, first page', $busyWallet, new TransactionHistoryFilters],
            '2-debit-min-amount' => ['busy wallet, type=debit&minAmount=1000', $busyWallet, new TransactionHistoryFilters(direction: EntryDirection::Debit, minAmount: 1000)],
            '3-deep-page' => ['busy wallet, page from the middle (cursor)', $busyWallet, new TransactionHistoryFilters(beforeEntryId: $deepCursor)],
            '4-one-old-month' => ['busy wallet, one month 6 months ago', $busyWallet, new TransactionHistoryFilters(from: $monthStart, to: $monthStart->endOfMonth())],
            '5-deposits' => ['busy wallet, transactionType=deposit', $busyWallet, new TransactionHistoryFilters(transactionType: TransactionType::Deposit)],
            '6-typical-wallet' => ['typical wallet, first page', $typicalWallet, new TransactionHistoryFilters],
            '7-typical-last-page' => ['typical wallet, its last page (oldest entries)', $typicalWallet, new TransactionHistoryFilters(beforeEntryId: $lastPageCursor)],
            '8-typical-old-month' => ['typical wallet, one month 11 months ago', $typicalWallet, new TransactionHistoryFilters(from: $oldMonthStart, to: $oldMonthStart->endOfMonth())],
        ];
    }

    /**
     * @return array{executionMs: float, buffers: int, rows: int, topNodes: string}
     */
    private function explain(string $sql): array
    {
        $result = json_decode((string) DB::selectOne("EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) {$sql}")->{'QUERY PLAN'}, true)[0];
        $plan = $result['Plan'];

        return [
            'executionMs' => (float) $result['Execution Time'],
            'buffers' => (int) ($plan['Shared Hit Blocks'] ?? 0) + (int) ($plan['Shared Read Blocks'] ?? 0),
            'rows' => (int) $plan['Actual Rows'],
            'topNodes' => $this->nodeChain($plan),
        ];
    }

    /**
     * The plan's spine, outermost node first, e.g. "Limit > Sort > Hash Join".
     *
     * @param  array<string, mixed>  $plan
     */
    private function nodeChain(array $plan, int $depth = 3): string
    {
        $name = (string) $plan['Node Type'].(isset($plan['Index Name']) ? " ({$plan['Index Name']})" : '');
        $children = $plan['Plans'] ?? [];

        return $depth === 1 || ! is_array($children) || $children === []
            ? $name
            : $name.' > '.$this->nodeChain($children[0], $depth - 1);
    }

    /**
     * @return array{Wallet|null, int}
     */
    private function walletByActivity(bool $busiest): array
    {
        $counts = DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.ledger_account_id')
            ->where('ledger_accounts.kind', 'customer_wallet')
            ->groupBy('ledger_accounts.wallet_id')
            ->orderByDesc(DB::raw('count(*)'))
            ->select('ledger_accounts.wallet_id', DB::raw('count(*) AS entries'))
            ->get();

        $row = $busiest ? $counts->first() : $counts->get(intdiv($counts->count(), 2));

        if ($row === null) {
            return [null, 0];
        }

        return [Wallet::query()->with('ledgerAccount')->find((string) $row->wallet_id), (int) $row->entries];
    }

    private function entryCount(Wallet $wallet): int
    {
        return DB::table('ledger_entries')->where('ledger_account_id', $wallet->ledgerAccount->id)->count();
    }
}
