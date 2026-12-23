<?php

namespace App\Modules\Reconciliation\Console;

use App\Modules\Reconciliation\Actions\GenerateReconciliationReport;
use App\Modules\Reconciliation\Reports\ReconciliationReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Reports discrepancies between financial records. Read-only: it never
 * corrects anything, because a discrepancy needs a person to work out what
 * happened before any money is moved to fix it.
 *
 * Exits with 1 when anything is inconsistent, so a scheduler or monitor can
 * alert on it.
 */
class ReconcileLedger extends Command
{
    protected $signature = 'ledger:reconcile
        {--format=table : table or json}
        {--wallet= : List only this wallet\'s balance comparison}
        {--all : List consistent wallets too, not only discrepancies}
        {--limit=100 : Maximum rows listed per section; counts are always complete}
        {--output= : Also write the JSON report to this file}';

    protected $description = 'Reconcile wallet balances, ledger entries and transaction records (read-only)';

    public function handle(GenerateReconciliationReport $generateReconciliationReport): int
    {
        $outputFormat = $this->option('format');

        if (! in_array($outputFormat, ['table', 'json'], true)) {
            $this->error('The format must be table or json.');

            return self::FAILURE;
        }

        $walletId = $this->option('wallet');

        if ($walletId !== null && ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $walletId)) {
            $this->error('The wallet must be a wallet ID (UUID).');

            return self::FAILURE;
        }

        $report = $generateReconciliationReport->handle(
            walletId: $walletId,
            includeConsistentWallets: (bool) $this->option('all'),
            limit: max(1, (int) $this->option('limit')),
        );
        $reportJson = json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (is_string($this->option('output')) && $this->option('output') !== '') {
            File::put($this->option('output'), $reportJson.PHP_EOL);
        }

        $outputFormat === 'json' ? $this->line($reportJson) : $this->renderTables($report);

        if ($report->isConsistent()) {
            return self::SUCCESS;
        }

        Log::error('Reconciliation found discrepancies between financial records.', [
            'discrepancies' => $report->discrepancyCount(),
            'wallet_discrepancies' => $report->walletDiscrepancyCount,
            'checks' => array_column($report->issues, 'count', 'check'),
        ]);

        return self::FAILURE;
    }

    private function renderTables(ReconciliationReport $report): void
    {
        $summary = $report->toArray()['summary'];

        $this->table(['Transactions', 'Count', 'Amount (kobo)'], [
            ['Opening balances', number_format($summary['openingBalances']['count']), number_format($summary['openingBalances']['amount'])],
            ['External deposits', number_format($summary['deposits']['count']), number_format($summary['deposits']['amount'])],
            ['Internal transfers', number_format($summary['transfers']['count']), number_format($summary['transfers']['amount'])],
        ]);

        $this->table(
            ['Wallet', 'Recorded', 'Expected', 'Difference', 'Status'],
            array_map(fn (array $walletRow): array => [$walletRow['walletId'], $walletRow['recordedBalance'], $walletRow['expectedBalance'], $walletRow['difference'], $walletRow['status']], $report->wallets),
        );
        $this->line(sprintf('%s wallet(s) checked, %s with a balance discrepancy.', number_format($summary['walletsChecked']), number_format($report->walletDiscrepancyCount)));

        $this->table(
            ['System account', 'Recorded', 'Expected', 'Difference', 'Status'],
            array_map(fn (array $systemAccountRow): array => [$systemAccountRow['account'], $systemAccountRow['recordedBalance'], $systemAccountRow['expectedBalance'], $systemAccountRow['difference'], $systemAccountRow['status']], $report->systemAccounts),
        );

        $this->table(
            ['Invariant', 'Expected', 'Actual', 'Status'],
            array_map(fn (array $invariantRow): array => [$invariantRow['invariant'], $invariantRow['expected'], $invariantRow['actual'], $invariantRow['status']], $report->invariants),
        );

        foreach ($report->issues as $issue) {
            $this->warn("{$issue['check']}: {$issue['count']} - {$issue['description']}");
            $this->table(
                ['Transaction', 'Wallet', 'Detail'],
                array_map(fn (array $issueExample): array => [$issueExample['transactionId'] ?? '', $issueExample['walletId'] ?? '', $issueExample['detail']], $issue['examples']),
            );
        }

        $report->isConsistent()
            ? $this->info('Consistent: no discrepancies found.')
            : $this->error("{$report->discrepancyCount()} discrepancy(ies) found. Nothing was changed.");
    }
}
