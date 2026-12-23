<?php

namespace App\Modules\Reconciliation\Actions;

use App\Modules\Reconciliation\Reports\ReconciliationReport;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Compares every financial record with every other one it should agree with,
 * and reports what does not. It never changes anything.
 *
 * Balances are stored, not derived: each ledger account keeps a balance
 * (the row that is locked, and whose CHECK forbids overdrafts) and each
 * entry keeps balance_after. So both kinds of check apply:
 *
 *   - balance checks: recorded balance against credits minus debits, the
 *     running balance on every entry, and whole-ledger invariants;
 *   - record checks: every transaction against its ledger entries, and
 *     against the business record its type requires (opening balance,
 *     PaymentX deposit or internal transfer).
 *
 * All checks run in one REPEATABLE READ, READ ONLY transaction: they see a
 * single consistent snapshot, so a transfer committing mid-report cannot
 * appear in one check and be missing from another, and PostgreSQL itself
 * rejects any write. The transaction is always rolled back.
 */
class GenerateReconciliationReport
{
    private const string NET = "CASE WHEN direction = 'credit' THEN amount ELSE -amount END";

    /** Each transaction's debited and credited account. Well-formed transactions have one of each. */
    private const string LEGS = <<<'SQL'
        legs AS (
            SELECT transaction_id,
                   (array_agg(ledger_account_id) FILTER (WHERE direction = 'debit'))[1] AS debit_account_id,
                   (array_agg(ledger_account_id) FILTER (WHERE direction = 'credit'))[1] AS credit_account_id
            FROM ledger_entries
            GROUP BY transaction_id
        )
        SQL;

    /**
     * @param  string|null  $walletId  limit the wallet balance list to this wallet
     * @param  bool  $includeConsistentWallets  list every wallet, not only discrepancies
     * @param  int  $limit  maximum rows listed per section; counts are always complete
     */
    public function handle(?string $walletId = null, bool $includeConsistentWallets = false, int $limit = 100): ReconciliationReport
    {
        DB::beginTransaction();

        try {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } else {
                // Called inside a caller's transaction (tests, mainly): its snapshot applies,
                // and rolling back this savepoint undoes READ ONLY again.
                DB::statement('SET TRANSACTION READ ONLY');
            }

            return new ReconciliationReport(
                generatedAt: now(),
                totals: $this->totals($walletId),
                wallets: $this->walletBalances($walletId, $includeConsistentWallets, $limit),
                walletDiscrepancies: $this->walletDiscrepancyCount($walletId),
                systemAccounts: $this->systemAccountBalances(),
                invariants: $this->invariants(),
                issues: $this->issues($limit),
            );
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @return array{openingBalances: array{count: int, amount: int}, deposits: array{count: int, amount: int}, transfers: array{count: int, amount: int}, walletsChecked: int}
     */
    private function totals(?string $walletId): array
    {
        $byType = collect(DB::select('SELECT type, count(*) AS count, coalesce(sum(amount), 0) AS amount FROM transactions GROUP BY type'))
            ->keyBy('type');
        $totalsFor = fn (string $type): array => [
            'count' => (int) ($byType[$type]->count ?? 0),
            'amount' => (int) ($byType[$type]->amount ?? 0),
        ];

        return [
            'openingBalances' => $totalsFor('opening_balance'),
            'deposits' => $totalsFor('deposit'),
            'transfers' => $totalsFor('transfer'),
            'walletsChecked' => DB::table('ledger_accounts')
                ->where('kind', 'customer_wallet')
                ->when($walletId, fn ($query, string $walletId) => $query->where('wallet_id', $walletId))
                ->count(),
        ];
    }

    /**
     * Recorded against expected balance for every ledger account, as a subquery.
     */
    private function accountBalancesSql(): string
    {
        $net = self::NET;

        return <<<SQL
            SELECT a.id, a.kind, a.wallet_id, a.system_code, a.balance AS recorded, coalesce(e.net, 0) AS expected
            FROM ledger_accounts a
            LEFT JOIN (SELECT ledger_account_id, sum({$net}) AS net FROM ledger_entries GROUP BY ledger_account_id) e
                ON e.ledger_account_id = a.id
            SQL;
    }

    /**
     * @return list<array{walletId: string, recordedBalance: int, expectedBalance: int, difference: int, status: 'consistent'|'discrepancy'}>
     */
    private function walletBalances(?string $walletId, bool $includeConsistentWallets, int $limit): array
    {
        $rows = DB::select(
            "SELECT * FROM ({$this->accountBalancesSql()}) b
             WHERE b.kind = 'customer_wallet'
               AND (CAST(? AS uuid) IS NULL OR b.wallet_id = CAST(? AS uuid))
               AND (CAST(? AS boolean) OR b.recorded <> b.expected)
             ORDER BY abs(b.recorded - b.expected) DESC, b.wallet_id
             LIMIT ?",
            [$walletId, $walletId, $includeConsistentWallets ? 'true' : 'false', $limit],
        );

        return array_values(array_map(fn (stdClass $row): array => [
            'walletId' => (string) $row->wallet_id,
            ...$this->balanceComparison((int) $row->recorded, (int) $row->expected),
        ], $rows));
    }

    private function walletDiscrepancyCount(?string $walletId): int
    {
        return (int) DB::selectOne(
            "SELECT count(*) AS count FROM ({$this->accountBalancesSql()}) b
             WHERE b.kind = 'customer_wallet' AND b.recorded <> b.expected
               AND (CAST(? AS uuid) IS NULL OR b.wallet_id = CAST(? AS uuid))",
            [$walletId, $walletId],
        )->count;
    }

    /**
     * @return list<array{account: string, recordedBalance: int, expectedBalance: int, difference: int, status: 'consistent'|'discrepancy'}>
     */
    private function systemAccountBalances(): array
    {
        $rows = DB::select("SELECT * FROM ({$this->accountBalancesSql()}) b WHERE b.kind = 'system' ORDER BY b.system_code");

        return array_values(array_map(fn (stdClass $row): array => [
            'account' => (string) $row->system_code,
            ...$this->balanceComparison((int) $row->recorded, (int) $row->expected),
        ], $rows));
    }

    /**
     * Whole-ledger totals that must hold whatever the individual rows say.
     *
     * @return list<array{invariant: string, expected: int, actual: int, status: 'consistent'|'discrepancy'}>
     */
    private function invariants(): array
    {
        $totals = DB::selectOne(<<<'SQL'
            SELECT
                (SELECT coalesce(sum(balance), 0) FROM ledger_accounts) AS all_balances,
                (SELECT balance FROM ledger_accounts WHERE system_code = 'paymentx_clearing') AS clearing_balance,
                (SELECT coalesce(sum(amount), 0) FROM deposits) AS deposited,
                (SELECT balance FROM ledger_accounts WHERE system_code = 'opening_balance') AS opening_account_balance,
                (SELECT coalesce(sum(amount), 0) FROM transactions WHERE type = 'opening_balance') AS opened
            SQL);

        $invariant = fn (string $name, int $expected, int $actual): array => [
            'invariant' => $name,
            'expected' => $expected,
            'actual' => $actual,
            'status' => $expected === $actual ? 'consistent' : 'discrepancy',
        ];

        return [
            // Every transaction moves money between two accounts, so money is never created or destroyed.
            $invariant('all_balances_sum_to_zero', 0, (int) $totals->all_balances),
            // PaymentX owes us exactly what it reported depositing.
            $invariant('paymentx_clearing_equals_minus_deposits', -(int) $totals->deposited, (int) $totals->clearing_balance),
            $invariant('opening_balance_account_equals_minus_openings', -(int) $totals->opened, (int) $totals->opening_account_balance),
        ];
    }

    /**
     * @return list<array{check: string, description: string, count: int, examples: list<array{transactionId: string|null, walletId: string|null, detail: string}>}>
     */
    private function issues(int $limit): array
    {
        $groups = [];

        foreach ($this->issueChecks() as $check => [$description, $sql]) {
            $rows = DB::select(
                "SELECT transaction_id::text AS transaction_id, wallet_id::text AS wallet_id, detail, count(*) OVER () AS total
                 FROM ({$sql}) found
                 ORDER BY transaction_id NULLS LAST, wallet_id NULLS LAST
                 LIMIT ?",
                [$limit],
            );

            if ($rows === []) {
                continue;
            }

            $groups[] = [
                'check' => $check,
                'description' => $description,
                'count' => (int) $rows[0]->total,
                'examples' => array_values(array_map(fn (stdClass $row): array => [
                    'transactionId' => $row->transaction_id,
                    'walletId' => $row->wallet_id,
                    'detail' => (string) $row->detail,
                ], $rows)),
            ];
        }

        return $groups;
    }

    /**
     * Each check is a query returning (transaction_id, wallet_id, detail), one row per problem.
     *
     * @return array<string, array{string, string}>
     */
    private function issueChecks(): array
    {
        $net = self::NET;
        $legs = self::LEGS;

        return [
            'unbalanced_entries' => ['Transactions without exactly one debit and one credit, each equal to the transaction amount, on two different accounts', <<<'SQL'
                SELECT t.id AS transaction_id, NULL::uuid AS wallet_id,
                       format('%s entries (%s debit, %s credit) on %s accounts; debits %s, credits %s, amount %s',
                              count(e.id), count(e.id) FILTER (WHERE e.direction = 'debit'), count(e.id) FILTER (WHERE e.direction = 'credit'),
                              count(DISTINCT e.ledger_account_id),
                              coalesce(sum(e.amount) FILTER (WHERE e.direction = 'debit'), 0),
                              coalesce(sum(e.amount) FILTER (WHERE e.direction = 'credit'), 0), t.amount) AS detail
                FROM transactions t
                LEFT JOIN ledger_entries e ON e.transaction_id = t.id
                GROUP BY t.id, t.amount
                HAVING NOT (
                    count(e.id) = 2
                    AND count(e.id) FILTER (WHERE e.direction = 'debit') = 1
                    AND count(e.id) FILTER (WHERE e.direction = 'credit') = 1
                    AND count(DISTINCT e.ledger_account_id) = 2
                    AND coalesce(sum(e.amount) FILTER (WHERE e.direction = 'debit'), 0) = t.amount
                    AND coalesce(sum(e.amount) FILTER (WHERE e.direction = 'credit'), 0) = t.amount
                )
                SQL],
            'running_balance_broken' => ['Accounts whose balance_after stops matching the running sum of their entries (first broken entry shown)', <<<SQL
                SELECT DISTINCT ON (r.ledger_account_id) r.transaction_id, a.wallet_id,
                       format('account %s, entry %s: balance_after %s, running sum %s',
                              coalesce(a.system_code, a.id::text), r.id, r.balance_after, r.running) AS detail
                FROM (
                    SELECT id, transaction_id, ledger_account_id, balance_after,
                           sum({$net}) OVER (PARTITION BY ledger_account_id ORDER BY id) AS running
                    FROM ledger_entries
                ) r
                JOIN ledger_accounts a ON a.id = r.ledger_account_id
                WHERE r.balance_after <> r.running
                ORDER BY r.ledger_account_id, r.id
                SQL],
            'opening_balance_wrong_accounts' => ['Opening balances not moving money from the opening_balance account to a customer wallet', <<<SQL
                WITH {$legs}
                SELECT t.id AS transaction_id, ca.wallet_id,
                       format('debited %s, credited %s', coalesce(da.system_code, da.kind, 'nothing'), coalesce(ca.system_code, ca.kind, 'nothing')) AS detail
                FROM transactions t
                LEFT JOIN legs l ON l.transaction_id = t.id
                LEFT JOIN ledger_accounts da ON da.id = l.debit_account_id
                LEFT JOIN ledger_accounts ca ON ca.id = l.credit_account_id
                WHERE t.type = 'opening_balance'
                  AND (da.system_code IS DISTINCT FROM 'opening_balance' OR ca.kind IS DISTINCT FROM 'customer_wallet')
                SQL],
            'deposit_record_missing' => ['Deposit transactions with no deposits record', <<<SQL
                WITH {$legs}
                SELECT t.id AS transaction_id, ca.wallet_id, 'no deposits record for this ledger transaction' AS detail
                FROM transactions t
                LEFT JOIN deposits d ON d.transaction_id = t.id
                LEFT JOIN legs l ON l.transaction_id = t.id
                LEFT JOIN ledger_accounts ca ON ca.id = l.credit_account_id
                WHERE t.type = 'deposit' AND d.transaction_id IS NULL
                SQL],
            'deposit_record_mismatch' => ['Deposits whose ledger entries disagree with the deposit record', <<<SQL
                WITH {$legs}
                SELECT t.id AS transaction_id, d.wallet_id,
                       concat_ws('; ',
                           CASE WHEN da.system_code IS DISTINCT FROM 'paymentx_clearing'
                                THEN 'debited ' || coalesce(da.system_code, da.wallet_id::text, 'nothing') || ' instead of paymentx_clearing' END,
                           CASE WHEN ca.wallet_id IS DISTINCT FROM d.wallet_id
                                THEN 'credited ' || coalesce(ca.wallet_id::text, ca.system_code, 'nothing') || ' instead of wallet ' || d.wallet_id END,
                           CASE WHEN d.amount <> t.amount
                                THEN 'deposit record says ' || d.amount || ', ledger moved ' || t.amount END) AS detail
                FROM transactions t
                JOIN deposits d ON d.transaction_id = t.id
                LEFT JOIN legs l ON l.transaction_id = t.id
                LEFT JOIN ledger_accounts da ON da.id = l.debit_account_id
                LEFT JOIN ledger_accounts ca ON ca.id = l.credit_account_id
                WHERE t.type = 'deposit'
                  AND (da.system_code IS DISTINCT FROM 'paymentx_clearing' OR ca.wallet_id IS DISTINCT FROM d.wallet_id OR d.amount <> t.amount)
                SQL],
            'deposit_without_processed_event' => ['Deposits that no processed PaymentX webhook event credited', <<<'SQL'
                SELECT d.transaction_id, d.wallet_id, 'no processed webhook event references this deposit' AS detail
                FROM deposits d
                WHERE NOT EXISTS (
                    SELECT 1 FROM webhook_events w WHERE w.deposit_transaction_id = d.transaction_id AND w.status = 'processed'
                )
                SQL],
            'transfer_record_missing' => ['Transfer transactions with no transfers record', <<<SQL
                WITH {$legs}
                SELECT t.id AS transaction_id, da.wallet_id, 'no transfers record for this ledger transaction' AS detail
                FROM transactions t
                LEFT JOIN transfers r ON r.transaction_id = t.id
                LEFT JOIN legs l ON l.transaction_id = t.id
                LEFT JOIN ledger_accounts da ON da.id = l.debit_account_id
                WHERE t.type = 'transfer' AND r.transaction_id IS NULL
                SQL],
            'transfer_record_mismatch' => ['Transfers whose ledger entries disagree with the transfer record', <<<SQL
                WITH {$legs}
                SELECT t.id AS transaction_id, r.source_wallet_id AS wallet_id,
                       concat_ws('; ',
                           CASE WHEN da.wallet_id IS DISTINCT FROM r.source_wallet_id
                                THEN 'debited ' || coalesce(da.wallet_id::text, da.system_code, 'nothing') || ' instead of source wallet ' || r.source_wallet_id END,
                           CASE WHEN ca.wallet_id IS DISTINCT FROM r.destination_wallet_id
                                THEN 'credited ' || coalesce(ca.wallet_id::text, ca.system_code, 'nothing') || ' instead of destination wallet ' || r.destination_wallet_id END,
                           CASE WHEN r.request_hash <> encode(sha256(convert_to(r.destination_wallet_id::text || '|' || t.amount || '|NGN', 'UTF8')), 'hex')
                                THEN 'the transfer request was for a different amount than the ledger moved (' || t.amount || ')' END) AS detail
                FROM transactions t
                JOIN transfers r ON r.transaction_id = t.id
                LEFT JOIN legs l ON l.transaction_id = t.id
                LEFT JOIN ledger_accounts da ON da.id = l.debit_account_id
                LEFT JOIN ledger_accounts ca ON ca.id = l.credit_account_id
                WHERE t.type = 'transfer'
                  AND (da.wallet_id IS DISTINCT FROM r.source_wallet_id
                       OR ca.wallet_id IS DISTINCT FROM r.destination_wallet_id
                       OR r.request_hash <> encode(sha256(convert_to(r.destination_wallet_id::text || '|' || t.amount || '|NGN', 'UTF8')), 'hex'))
                SQL],
            'record_on_wrong_transaction_type' => ['Transfer or deposit records attached to a transaction of another type', <<<'SQL'
                SELECT t.id AS transaction_id, r.source_wallet_id AS wallet_id, 'transfer record on a ' || t.type || ' transaction' AS detail
                FROM transfers r JOIN transactions t ON t.id = r.transaction_id
                WHERE t.type <> 'transfer'
                UNION ALL
                SELECT t.id, d.wallet_id, 'deposit record on a ' || t.type || ' transaction'
                FROM deposits d JOIN transactions t ON t.id = d.transaction_id
                WHERE t.type <> 'deposit'
                SQL],
            'processed_event_without_deposit' => ['PaymentX events marked processed that credited no deposit', <<<'SQL'
                SELECT NULL::uuid AS transaction_id, NULL::uuid AS wallet_id,
                       'event ' || w.event_id || ' is processed but references no deposit' AS detail
                FROM webhook_events w
                WHERE w.status = 'processed' AND w.deposit_transaction_id IS NULL
                SQL],
            'wallet_without_ledger_account' => ['Wallets with no ledger account, which therefore cannot hold money', <<<'SQL'
                SELECT NULL::uuid AS transaction_id, w.id AS wallet_id, 'wallet has no ledger account' AS detail
                FROM wallets w
                LEFT JOIN ledger_accounts a ON a.wallet_id = w.id
                WHERE a.id IS NULL
                SQL],
        ];
    }

    /**
     * @return array{recordedBalance: int, expectedBalance: int, difference: int, status: 'consistent'|'discrepancy'}
     */
    private function balanceComparison(int $recorded, int $expected): array
    {
        return [
            'recordedBalance' => $recorded,
            'expectedBalance' => $expected,
            'difference' => $recorded - $expected,
            'status' => $recorded === $expected ? 'consistent' : 'discrepancy',
        ];
    }
}
