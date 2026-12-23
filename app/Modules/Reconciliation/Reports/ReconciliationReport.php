<?php

namespace App\Modules\Reconciliation\Reports;

use Carbon\CarbonImmutable;

/**
 * The outcome of one reconciliation run. Purely descriptive: producing it
 * changes nothing, and nothing in it is ever applied automatically.
 *
 * @phpstan-type BalanceRow array{recordedBalance: int, expectedBalance: int, difference: int, status: 'consistent'|'discrepancy'}
 * @phpstan-type WalletRow array{walletId: string, recordedBalance: int, expectedBalance: int, difference: int, status: 'consistent'|'discrepancy'}
 * @phpstan-type SystemAccountRow array{account: string, recordedBalance: int, expectedBalance: int, difference: int, status: 'consistent'|'discrepancy'}
 * @phpstan-type InvariantRow array{invariant: string, expected: int, actual: int, status: 'consistent'|'discrepancy'}
 * @phpstan-type IssueGroup array{check: string, description: string, count: int, examples: list<array{transactionId: string|null, walletId: string|null, detail: string}>}
 * @phpstan-type TypeTotals array{count: int, amount: int}
 */
final readonly class ReconciliationReport
{
    /**
     * @param  array{openingBalances: TypeTotals, deposits: TypeTotals, transfers: TypeTotals, walletsChecked: int}  $totals
     * @param  list<WalletRow>  $wallets  only discrepancies, unless every wallet was requested
     * @param  int  $walletDiscrepancyCount  across every checked wallet, even when the list is capped
     * @param  list<SystemAccountRow>  $systemAccounts
     * @param  list<InvariantRow>  $invariants
     * @param  list<IssueGroup>  $issues  only checks that found something
     */
    public function __construct(
        public CarbonImmutable $generatedAt,
        public array $totals,
        public array $wallets,
        public int $walletDiscrepancyCount,
        public array $systemAccounts,
        public array $invariants,
        public array $issues,
    ) {}

    public function discrepancyCount(): int
    {
        return $this->walletDiscrepancyCount
            + count(array_filter($this->systemAccounts, fn (array $systemAccountRow): bool => $systemAccountRow['status'] === 'discrepancy'))
            + count(array_filter($this->invariants, fn (array $invariantRow): bool => $invariantRow['status'] === 'discrepancy'))
            + array_sum(array_column($this->issues, 'count'));
    }

    public function isConsistent(): bool
    {
        return $this->discrepancyCount() === 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'generatedAt' => $this->generatedAt->toIso8601ZuluString(),
            'status' => $this->isConsistent() ? 'consistent' : 'discrepancies_found',
            'summary' => [...$this->totals, 'discrepancies' => $this->discrepancyCount()],
            'wallets' => $this->wallets,
            'systemAccounts' => $this->systemAccounts,
            'invariants' => $this->invariants,
            'issues' => $this->issues,
        ];
    }
}
