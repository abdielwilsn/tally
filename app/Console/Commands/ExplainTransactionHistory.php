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

    public function handle(WalletTransactionHistory $walletTransactionHistory): int
    {
        [$busyWallet, $busyWalletEntryCount] = $this->findWalletByActivity(busiest: true);
        [$typicalWallet, $typicalWalletEntryCount] = $this->findWalletByActivity(busiest: false);

        if ($busyWallet === null || $typicalWallet === null) {
            $this->error('No wallet history found. Run perf:seed-history first.');

            return self::FAILURE;
        }

        // Fresh statistics and visibility map, so the plans reflect the schema rather than stale estimates.
        DB::statement('VACUUM (ANALYZE) ledger_entries');
        DB::statement('VACUUM (ANALYZE) transactions');

        $this->info(sprintf('Busy wallet %s has %s entries; typical wallet %s has %s.', $busyWallet->id, number_format($busyWalletEntryCount), $typicalWallet->id, number_format($typicalWalletEntryCount)));

        $savedPlanLabel = $this->option('save');
        $timedRunCount = max(1, (int) $this->option('runs'));
        $resultRows = [];

        foreach ($this->representativeRequests($busyWallet, $typicalWallet) as $requestKey => [$description, $wallet, $filters]) {
            $historySql = $walletTransactionHistory->buildHistoryQuery($wallet, $filters)->limit($filters->limit + 1)->toRawSql();

            // One untimed run to warm the cache, then the timed runs.
            $this->measureQueryPlan($historySql);
            $timedRuns = collect(range(1, $timedRunCount))->map(fn (): array => $this->measureQueryPlan($historySql));
            $medianRun = $timedRuns->sortBy('executionMs')->values()[intdiv($timedRunCount, 2)];

            $resultRows[] = [$requestKey, $description, sprintf('%.3f', $medianRun['executionMs']), number_format($medianRun['buffers']), $medianRun['rows'], $medianRun['topNodes']];

            if (is_string($savedPlanLabel) && $savedPlanLabel !== '') {
                $planText = collect(DB::select("EXPLAIN (ANALYZE, BUFFERS) {$historySql}"))->pluck('QUERY PLAN')->implode("\n");
                File::ensureDirectoryExists(base_path("docs/performance/{$savedPlanLabel}"));
                File::put(base_path("docs/performance/{$savedPlanLabel}/{$requestKey}.txt"), "-- {$description}\n{$historySql};\n\n{$planText}\n");
            }
        }

        $this->table(['Case', 'Request', 'Median ms', 'Buffers', 'Rows', 'Plan'], $resultRows);

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{string, Wallet, TransactionHistoryFilters}>
     */
    private function representativeRequests(Wallet $busyWallet, Wallet $typicalWallet): array
    {
        $middleEntryId = (int) DB::table('ledger_entries')
            ->where('ledger_account_id', $busyWallet->ledgerAccount->id)
            ->orderByDesc('id')
            ->offset(intdiv($this->countWalletEntries($busyWallet), 2))
            ->value('id');
        // Leaves fewer than a page of older entries, so the query must reach the wallet's oldest one.
        $lastPageStartEntryId = (int) DB::table('ledger_entries')
            ->where('ledger_account_id', $typicalWallet->ledgerAccount->id)
            ->orderBy('id')
            ->offset(10)
            ->value('id');
        $sixMonthsAgoStart = now()->utc()->subMonths(6)->startOfMonth();
        $elevenMonthsAgoStart = now()->utc()->subMonths(11)->startOfMonth();

        return [
            '1-first-page' => ['busy wallet, first page', $busyWallet, new TransactionHistoryFilters],
            '2-debit-min-amount' => ['busy wallet, type=debit&minAmount=1000', $busyWallet, new TransactionHistoryFilters(direction: EntryDirection::Debit, minAmount: 1000)],
            '3-deep-page' => ['busy wallet, page from the middle (cursor)', $busyWallet, new TransactionHistoryFilters(beforeEntryId: $middleEntryId)],
            '4-one-old-month' => ['busy wallet, one month 6 months ago', $busyWallet, new TransactionHistoryFilters(from: $sixMonthsAgoStart, to: $sixMonthsAgoStart->endOfMonth())],
            '5-deposits' => ['busy wallet, transactionType=deposit', $busyWallet, new TransactionHistoryFilters(transactionType: TransactionType::Deposit)],
            '6-typical-wallet' => ['typical wallet, first page', $typicalWallet, new TransactionHistoryFilters],
            '7-typical-last-page' => ['typical wallet, its last page (oldest entries)', $typicalWallet, new TransactionHistoryFilters(beforeEntryId: $lastPageStartEntryId)],
            '8-typical-old-month' => ['typical wallet, one month 11 months ago', $typicalWallet, new TransactionHistoryFilters(from: $elevenMonthsAgoStart, to: $elevenMonthsAgoStart->endOfMonth())],
        ];
    }

    /**
     * @return array{executionMs: float, buffers: int, rows: int, topNodes: string}
     */
    private function measureQueryPlan(string $sql): array
    {
        $explainOutput = json_decode((string) DB::selectOne("EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) {$sql}")->{'QUERY PLAN'}, true)[0];
        $queryPlan = $explainOutput['Plan'];

        return [
            'executionMs' => (float) $explainOutput['Execution Time'],
            'buffers' => (int) ($queryPlan['Shared Hit Blocks'] ?? 0) + (int) ($queryPlan['Shared Read Blocks'] ?? 0),
            'rows' => (int) $queryPlan['Actual Rows'],
            'topNodes' => $this->describePlanNodes($queryPlan),
        ];
    }

    /**
     * The plan's spine, outermost node first, e.g. "Limit > Sort > Hash Join".
     *
     * @param  array<string, mixed>  $planNode
     */
    private function describePlanNodes(array $planNode, int $maxDepth = 3): string
    {
        $nodeDescription = (string) $planNode['Node Type'].(isset($planNode['Index Name']) ? " ({$planNode['Index Name']})" : '');
        $childNodes = $planNode['Plans'] ?? [];

        return $maxDepth === 1 || ! is_array($childNodes) || $childNodes === []
            ? $nodeDescription
            : $nodeDescription.' > '.$this->describePlanNodes($childNodes[0], $maxDepth - 1);
    }

    /**
     * @return array{Wallet|null, int}
     */
    private function findWalletByActivity(bool $busiest): array
    {
        $entryCountsByWallet = DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.ledger_account_id')
            ->where('ledger_accounts.kind', 'customer_wallet')
            ->groupBy('ledger_accounts.wallet_id')
            ->orderByDesc(DB::raw('count(*)'))
            ->select('ledger_accounts.wallet_id', DB::raw('count(*) AS entries'))
            ->get();

        $selectedWalletRow = $busiest ? $entryCountsByWallet->first() : $entryCountsByWallet->get(intdiv($entryCountsByWallet->count(), 2));

        if ($selectedWalletRow === null) {
            return [null, 0];
        }

        return [Wallet::query()->with('ledgerAccount')->find((string) $selectedWalletRow->wallet_id), (int) $selectedWalletRow->entries];
    }

    private function countWalletEntries(Wallet $wallet): int
    {
        return DB::table('ledger_entries')->where('ledger_account_id', $wallet->ledgerAccount->id)->count();
    }
}
