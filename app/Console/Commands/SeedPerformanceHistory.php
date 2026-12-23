<?php

namespace App\Console\Commands;

use App\Modules\Reconciliation\Actions\GenerateReconciliationReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Generates a large, financially consistent transaction history for the
 * performance exercise, in one set-based SQL pass.
 *
 * Every row goes through the same constraints and triggers as application
 * writes: accounts open at zero, only balances change, and the deferred
 * trigger checks at COMMIT that every transaction's debits equal its
 * credits. Consistency is designed in rather than assumed:
 *
 *   - Each wallet's opening balance covers all of its later debits, so no
 *     customer balance is ever negative at any point in its history.
 *   - Entries are inserted in chronological order, so entry IDs (the
 *     history's sort order) follow the order in which balances changed,
 *     and balance_after is the running sum per account in that order.
 *   - Stored balances are set to credits minus debits.
 *
 * The result is then checked with the same read-only reconciliation as
 * ledger:reconcile, and the command fails if it finds any discrepancy.
 * Same --seed, same data.
 */
class SeedPerformanceHistory extends Command
{
    protected $signature = 'perf:seed-history
        {--wallets=1000 : Customer wallets to create; wallet 1 is a busy merchant}
        {--transactions=100000 : Transactions to create, including one opening balance per wallet}
        {--months=12 : Spread the transactions over this many months up to now}
        {--hot-share=0.3 : Share of transfers that involve the merchant wallet}
        {--seed=42 : Random seed, for reproducible data}';

    protected $description = 'Generate a large, consistent transaction history for the performance exercise';

    /** Share of non-opening transactions that are PaymentX deposits; the rest are transfers. */
    private const float DEPOSIT_SHARE = 0.2;

    public function handle(GenerateReconciliationReport $generateReconciliationReport): int
    {
        if ($this->laravel->isProduction()) {
            $this->error('Refusing to generate synthetic financial data in production.');

            return self::FAILURE;
        }

        $walletCount = (int) $this->option('wallets');
        $transactionCount = (int) $this->option('transactions');
        $monthCount = max(1, (int) $this->option('months'));
        $merchantTransferShare = min(1.0, max(0.0, (float) $this->option('hot-share')));
        $randomSeed = (int) $this->option('seed');

        if ($walletCount < 3 || $transactionCount <= $walletCount) {
            $this->error('Use at least 3 wallets and more transactions than wallets (each wallet gets one opening balance).');

            return self::FAILURE;
        }

        $this->info(sprintf('Generating %s transactions for %s wallets in database "%s"...', number_format($transactionCount), number_format($walletCount), DB::connection()->getDatabaseName()));
        $startedAt = microtime(true);

        DB::transaction(fn () => $this->generateHistory($walletCount, $transactionCount - $walletCount, $monthCount, $merchantTransferShare, $randomSeed));

        $this->info(sprintf('Generated and committed in %.1fs.', microtime(true) - $startedAt));

        return $this->verifyLedgerIsConsistent($generateReconciliationReport) ? self::SUCCESS : self::FAILURE;
    }

    private function generateHistory(int $walletCount, int $nonOpeningTransactionCount, int $monthCount, float $merchantTransferShare, int $randomSeed): void
    {
        // setseed() takes a value in [-1, 1]; map the integer seed into that range.
        DB::select('SELECT setseed(?)', [fmod($randomSeed / 2147483647, 1.0)]);

        $historyEnd = now()->startOfSecond();

        // Every parameter is bound once, here; the statements below read them from this row.
        DB::statement(<<<'SQL'
            CREATE TEMP TABLE perf_params ON COMMIT DROP AS
            SELECT CAST(? AS int) AS wallets, CAST(? AS int) AS moves,
                   CAST(? AS float8) AS deposit_share, CAST(? AS float8) AS hot_share,
                   CAST(? AS timestamptz) AS start_at, CAST(? AS timestamptz) AS end_at, CAST(? AS text) AS run
            SQL, [$walletCount, $nonOpeningTransactionCount, self::DEPOSIT_SHARE, $merchantTransferShare, $historyEnd->subMonths($monthCount)->format('Y-m-d H:i:sP'), $historyEnd->format('Y-m-d H:i:sP'), $historyEnd->format('YmdHis')]);

        DB::statement(<<<'SQL'
            CREATE TEMP TABLE perf_wallets ON COMMIT DROP AS
            SELECT n, uuidv7() AS customer_id, uuidv7() AS wallet_id, uuidv7() AS account_id
            FROM perf_params p, generate_series(1, p.wallets) AS n
            SQL);

        DB::insert(<<<'SQL'
            INSERT INTO customers (id, name, email, created_at, updated_at)
            SELECT w.customer_id,
                   CASE WHEN w.n = 1 THEN 'Perf Merchant' ELSE 'Perf Customer ' || w.n END,
                   'perf-' || p.run || '-' || w.n || '@example.test',
                   p.start_at - interval '2 days', p.start_at - interval '2 days'
            FROM perf_wallets w, perf_params p
            SQL);

        DB::insert(<<<'SQL'
            INSERT INTO wallets (id, customer_id, currency, created_at, updated_at)
            SELECT w.wallet_id, w.customer_id, 'NGN', p.start_at - interval '2 days', p.start_at - interval '2 days'
            FROM perf_wallets w, perf_params p
            SQL);

        DB::insert(<<<'SQL'
            INSERT INTO ledger_accounts (id, kind, wallet_id, currency, balance, created_at, updated_at)
            SELECT w.account_id, 'customer_wallet', w.wallet_id, 'NGN', 0, p.start_at - interval '2 days', p.start_at - interval '2 days'
            FROM perf_wallets w, perf_params p
            SQL);

        // One row per non-opening transaction. Amounts are log-uniform between
        // 100 kobo (NGN 1) and 5,000,000 kobo (NGN 50,000): mostly small, some large.
        // The merchant (wallet 1) mostly receives payments and sometimes pays out.
        DB::statement(<<<'SQL'
            CREATE TEMP TABLE perf_moves ON COMMIT DROP AS
            WITH draws AS (
                SELECT random() AS r_kind, random() AS r_hot, random() AS r_dir, random() AS r_a,
                       random() AS r_b, random() AS r_amount, random() AS r_time
                FROM perf_params p, generate_series(1, p.moves)
            ), shaped AS (
                SELECT CASE WHEN d.r_kind < p.deposit_share THEN 'deposit' ELSE 'transfer' END AS type,
                       floor(100 * exp(d.r_amount * ln(50000)))::bigint AS amount,
                       date_trunc('second', p.start_at + d.r_time * (p.end_at - p.start_at)) AS created_at,
                       2 + floor(d.r_a * (p.wallets - 1))::int AS other_a,
                       2 + floor(d.r_b * (p.wallets - 2))::int AS other_b,
                       d.r_hot < p.hot_share AS involves_merchant,
                       d.r_dir < 0.8 AS merchant_receives,
                       1 + floor(d.r_a * p.wallets)::int AS any_wallet
                FROM draws d, perf_params p
            )
            SELECT type, amount, created_at,
                   CASE
                       WHEN type = 'deposit' THEN NULL
                       WHEN involves_merchant AND merchant_receives THEN other_a
                       WHEN involves_merchant THEN 1
                       ELSE other_a
                   END AS source_n,
                   CASE
                       WHEN type = 'deposit' THEN any_wallet
                       WHEN involves_merchant AND merchant_receives THEN 1
                       WHEN involves_merchant THEN other_a
                       WHEN other_b >= other_a THEN other_b + 1
                       ELSE other_b
                   END AS destination_n
            FROM shaped
            SQL);

        // Opening balances come first, and each covers every later debit of its wallet plus NGN 1,000-10,000.
        DB::statement(<<<'SQL'
            CREATE TEMP TABLE perf_transactions ON COMMIT DROP AS
            WITH openings AS (
                SELECT 'opening_balance' AS type,
                       coalesce(debits.total, 0) + 100000 + floor(random() * 900000)::bigint AS amount,
                       p.start_at - interval '1 day' + w.n * interval '1 second' AS created_at,
                       NULL::int AS source_n, w.n AS destination_n, 0 AS phase
                FROM perf_wallets w
                CROSS JOIN perf_params p
                LEFT JOIN (SELECT source_n, sum(amount) AS total FROM perf_moves GROUP BY source_n) debits ON debits.source_n = w.n
            ), combined AS (
                SELECT * FROM openings
                UNION ALL
                SELECT type, amount, created_at, source_n, destination_n, 1 AS phase FROM perf_moves
            )
            SELECT row_number() OVER (ORDER BY phase, created_at, random()) AS ord, uuidv7() AS id, c.*,
                   CASE c.type
                       WHEN 'opening_balance' THEN (SELECT id FROM ledger_accounts WHERE system_code = 'opening_balance')
                       WHEN 'deposit' THEN (SELECT id FROM ledger_accounts WHERE system_code = 'paymentx_clearing')
                       ELSE source.account_id
                   END AS debit_account_id,
                   destination.account_id AS credit_account_id,
                   source.wallet_id AS source_wallet_id,
                   destination.wallet_id AS destination_wallet_id
            FROM combined c
            JOIN perf_wallets destination ON destination.n = c.destination_n
            LEFT JOIN perf_wallets source ON source.n = c.source_n
            SQL);

        DB::insert(<<<'SQL'
            INSERT INTO transactions (id, type, amount, currency, created_at)
            SELECT id, type, amount, 'NGN', created_at FROM perf_transactions ORDER BY ord
            SQL);

        DB::statement(<<<'SQL'
            CREATE TEMP TABLE perf_entries ON COMMIT DROP AS
            SELECT id AS transaction_id, debit_account_id AS account_id, 'debit' AS direction, amount, -amount AS delta, ord, 0 AS side, created_at FROM perf_transactions
            UNION ALL
            SELECT id, credit_account_id, 'credit', amount, amount, ord, 1, created_at FROM perf_transactions
            SQL);

        // Inserted in (transaction, debit-then-credit) order, so entry IDs follow the order balances changed.
        DB::insert(<<<'SQL'
            INSERT INTO ledger_entries (transaction_id, ledger_account_id, direction, amount, balance_after, created_at)
            SELECT e.transaction_id, e.account_id, e.direction, e.amount,
                   a.balance + sum(e.delta) OVER (PARTITION BY e.account_id ORDER BY e.ord, e.side ROWS UNBOUNDED PRECEDING),
                   e.created_at
            FROM perf_entries e
            JOIN ledger_accounts a ON a.id = e.account_id
            ORDER BY e.ord, e.side
            SQL);

        DB::update(<<<'SQL'
            UPDATE ledger_accounts a
            SET balance = a.balance + totals.delta, updated_at = now()
            FROM (SELECT account_id, sum(delta) AS delta FROM perf_entries GROUP BY account_id) totals
            WHERE a.id = totals.account_id
            SQL);

        // The records a real transfer or deposit leaves next to its ledger transaction.
        DB::insert(<<<'SQL'
            INSERT INTO transfers (transaction_id, source_wallet_id, destination_wallet_id, reference, request_hash, created_at)
            SELECT t.id, t.source_wallet_id, t.destination_wallet_id, 'PERF-' || p.run || '-' || t.ord,
                   encode(sha256(convert_to(t.destination_wallet_id::text || '|' || t.amount || '|NGN', 'UTF8')), 'hex'),
                   t.created_at
            FROM perf_transactions t, perf_params p WHERE t.type = 'transfer'
            SQL);

        DB::insert(<<<'SQL'
            INSERT INTO deposits (transaction_id, provider, provider_reference, wallet_id, amount, currency, created_at)
            SELECT t.id, 'paymentx', 'PERF-' || p.run || '-' || t.ord, t.destination_wallet_id, t.amount, 'NGN', t.created_at
            FROM perf_transactions t, perf_params p WHERE t.type = 'deposit'
            SQL);

        // Every real deposit was credited by a processed PaymentX webhook event. The payload hash is
        // computed over the same canonical JSON (keys sorted at every level) that ReceivePaymentXEvent hashes.
        DB::insert(<<<'SQL'
            INSERT INTO webhook_events (id, provider, event_id, event_type, payload, payload_hash, status,
                                        deposit_transaction_id, delivery_count, received_at, processed_at, created_at, updated_at)
            SELECT uuidv7(), 'paymentx', event.event_id, 'deposit.success', event.canonical::jsonb,
                   encode(sha256(convert_to(event.canonical, 'UTF8')), 'hex'), 'processed',
                   event.transaction_id, 1, event.created_at, event.created_at, event.created_at, event.created_at
            FROM (
                SELECT t.id AS transaction_id, t.created_at, 'evt-perf-' || p.run || '-' || t.ord AS event_id,
                       format('{"data":{"amount":%s,"currency":"NGN","reference":"PERF-%s-%s","status":"successful","walletId":"%s"},"eventId":"evt-perf-%s-%s","eventType":"deposit.success"}',
                              t.amount, p.run, t.ord, t.destination_wallet_id, p.run, t.ord) AS canonical
                FROM perf_transactions t, perf_params p
                WHERE t.type = 'deposit'
            ) event
            SQL);

        // ON COMMIT DROP would also remove them, but only when the outermost transaction commits.
        DB::statement('DROP TABLE perf_entries, perf_transactions, perf_moves, perf_wallets, perf_params');
    }

    /**
     * Reconcile the whole ledger, not just the rows generated, with the same
     * read-only report as ledger:reconcile.
     */
    private function verifyLedgerIsConsistent(GenerateReconciliationReport $generateReconciliationReport): bool
    {
        $report = $generateReconciliationReport->handle(limit: 5);

        $this->table(['Table', 'Rows'], collect(['customers', 'wallets', 'transactions', 'ledger_entries', 'transfers', 'deposits', 'webhook_events'])
            ->map(fn (string $tableName): array => [$tableName, number_format(DB::table($tableName)->count())])
            ->all());

        if ($report->isConsistent()) {
            $this->info('Reconciliation: consistent, no discrepancies.');

            return true;
        }

        $this->error("Reconciliation found {$report->discrepancyCount()} discrepancy(ies). Run `php artisan ledger:reconcile` for details.");

        return false;
    }
}
