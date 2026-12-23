# Transaction history: performance exercise

This exercise covers the query behind `GET /wallets/{walletId}/transactions`: how it was measured, what the plans showed, the index that was added, and what is still slow and why.

## The query

`WalletTransactionHistory::query()` builds the same SQL for the endpoint and for the measurements:

```sql
SELECT e.id, e.transaction_id, t.type, e.direction, e.amount, e.balance_after, t.currency, e.created_at
FROM ledger_entries e
JOIN transactions t ON t.id = e.transaction_id
WHERE e.ledger_account_id = $1
  [AND e.direction = …] [AND t.type = …] [AND e.amount >= … / <= …]
  [AND e.created_at >= … / <= …] [AND e.id < $cursor]
ORDER BY e.id DESC
LIMIT 21          -- page size + 1, to detect a next page without COUNT
```

The sort is by entry ID because, for one account, IDs are assigned while the account's row lock is held, so they follow the exact order in which `balance_after` was computed. Pagination is keyset (`id < cursor`), not `OFFSET`, so a deep page costs the same as the first.

## Reproducing

```bash
createdb tally_perf
DB_DATABASE=tally_perf php artisan migrate
DB_DATABASE=tally_perf php artisan migrate:rollback --step=1      # start without the history index
DB_DATABASE=tally_perf php artisan perf:seed-history              # 100k transactions, 1,000 wallets
DB_DATABASE=tally_perf php artisan perf:explain-history --save=before
DB_DATABASE=tally_perf php artisan migrate                        # add the index
DB_DATABASE=tally_perf php artisan perf:explain-history --save=after
```

The 10x run used `--wallets=10000 --transactions=1000000` with the labels `large-before` and `large-after`. The full text plans for every case are in [`docs/performance/`](performance/).

### The dataset

`perf:seed-history` generates data with set-based SQL: about 5 seconds for 100k transactions and about 55 seconds for 1M. Every row still passes through the schema's constraints and triggers, including the deferred check at commit that each transaction's debits equal its credits.

- **Mix:** one opening balance per wallet. The rest are about 80% transfers (each with its `transfers` row) and about 20% PaymentX deposits (each with its `deposits` row).
- **Skew:** wallet 1 is a busy merchant. It is on one side of about 30% of transfers and has about 12% of all entries. Typical wallets have about 155 entries.
- **Amounts:** log-uniform from 100 kobo (₦1) to 5,000,000 kobo (₦50,000), so mostly small.
- **Time:** spread over the last 12 months.
- **Consistency by construction:**
  - each opening balance covers all of that wallet's later debits, so no customer balance is ever negative;
  - entries are inserted in chronological order;
  - `balance_after` is the running sum for each account.
- **Verified afterwards:** the command checks the whole ledger and fails on any discrepancy:
  - transactions that don't balance;
  - account balances that don't equal credits minus debits;
  - broken `balance_after` chains;
  - negative customer balances;
  - transfers and deposits without their records.

  The same seed always produces the same data.

### Method

- `perf:explain-history` runs `VACUUM (ANALYZE)` first, so statistics and the visibility map are current.
- For each case it runs `EXPLAIN (ANALYZE, BUFFERS)` once to warm the cache, then 5 more times, and reports the median execution time.
- **Buffers** are the shared blocks read or hit (8 kB each). They measure how much data a plan touches, which is steadier than timings on a laptop where everything is cached.

Environment: PostgreSQL 19 on an Apple-silicon laptop, default configuration, so the whole dataset fits in memory. Absolute times are optimistic; the buffer counts carry over to other machines.

## Results

### 100k transactions (200k entries)

| Case | Request | Before ms | Before buffers | After ms | After buffers |
|---|---|---:|---:|---:|---:|
| 1 | Busy wallet, first page | 0.032 | 73 | 0.026 | 73 |
| 2 | Busy wallet, `type=debit&minAmount=1000` | 0.064 | 89 | 0.053 | 89 |
| 3 | Busy wallet, a page from the middle (cursor) | 0.027 | 73 | 0.022 | 73 |
| 4 | Busy wallet, one month 6 months ago | 3.809 | 1,508 | 3.728 | 1,508 |
| 5 | Busy wallet, `transactionType=deposit` | 18.236 | 75,436 | 19.677 | 75,436 |
| 6 | Typical wallet, first page | **0.857** | **476** | **0.022** | **108** |
| 7 | Typical wallet, its last page | 0.165 | 97 | 0.015 | 51 |
| 8 | Typical wallet, one month 11 months ago | 0.038 | 194 | 0.045 | 195 |

### 1M transactions (2M entries, 10,000 wallets)

| Case | Request | Before ms | Before buffers | After ms | After buffers |
|---|---|---:|---:|---:|---:|
| 1 | Busy wallet, first page | 0.022 | 73 | 0.022 | 73 |
| 2 | Busy wallet, `type=debit&minAmount=1000` | 0.059 | 92 | 0.060 | 92 |
| 3 | Busy wallet, a page from the middle (cursor) | 0.020 | 73 | 0.022 | 73 |
| 4 | Busy wallet, one month 6 months ago | 38.551 | 14,450 | 41.236 | 14,450 |
| 5 | Busy wallet, `transactionType=deposit` | 236.895 | 753,981 | 258.296 | 753,981 |
| 6 | Typical wallet, first page | **0.123** | **776** | **0.019** | **108** |
| 7 | Typical wallet, its last page | 0.031 | 198 | 0.010 | 53 |
| 8 | Typical wallet, one month 11 months ago | 0.032 | 198 | 0.043 | 198 |

## Findings

### 1. Without the index, typical wallets pay for everyone else's activity

With only the single-column index on `ledger_account_id`, PostgreSQL has two ways to produce "this account's newest 21 entries":

- **Walk the primary key backwards, newest first, and discard other accounts' rows** (`Index Scan Backward using ledger_entries_pkey`, `Rows Removed by Filter`). This is cheap only if the account's entries are dense among the newest rows. For a typical wallet at 100k transactions it read 476 buffers to return 21 rows.
- **Fetch all of the account's entries through the account index, then sort them** (`Bitmap Heap Scan` → `Sort`). The cost grows with the wallet's lifetime history, not with the page size. At 1M transactions the planner switched case 6 to this plan: 776 buffers.

The planner picks between these from estimates, so the same request can change plan as data grows. That is a latent problem even where today's times are small.

### 2. The fix: an index on `(ledger_account_id, id)`

[`2026_12_23_190415_add_history_index_to_ledger_entries.php`](../database/migrations/2026_12_23_190415_add_history_index_to_ledger_entries.php) adds `ledger_entries (ledger_account_id, id)`. For one account the index entries are already in ID order, so PostgreSQL reads them backwards from the newest (or from the cursor) and stops after 21 rows. There is no sort and no other account's rows are touched.

- **Typical-wallet pages, with or without a cursor, now cost about 100 buffers** however large the table or the wallet's history grows. Case 6 went from 476 to 108 buffers (39x faster) at 100k, and from 776 to 108 buffers (6.5x faster) at 1M. The plan no longer depends on how recently the wallet was active.
- **Busy-wallet pages (cases 1–3) were already about 0.02 ms and stay that way.** The busy wallet owns about 12% of entries, so walking the primary key finds 21 of its rows almost immediately. The planner keeps that plan, which is as good as the new index for this wallet.
- **It replaces the old index rather than adding to it.** `ledger_account_id` is its leading column, so it still serves the foreign-key lookups the old index was there for.
- **It is created `CONCURRENTLY`, with the migration running outside a transaction.** On a live ledger the build does not block inserts.

**Cost:** 77 MB against 13 MB for the old index at 2M entries, about 32 extra bytes per entry. The old index was small because PostgreSQL deduplicates repeated keys, and an account ID repeats on every one of its entries. `(account, id)` is unique per row, so nothing deduplicates. Each insert maintains one index on this column either way, so the extra write cost is small.

### 3. Still slow: filters whose matches sit far from the newest rows

Cases 4 and 5 did not change, and they grow linearly with the table (about 4 ms → 40 ms, and 18 ms → 240 ms, at 10x the data). The causes are planner limits, not a missing index on `ledger_entries`.

**Case 4 (busy wallet, an old month).**
- **The plan:** walk the primary key backwards and filter on `created_at`. It passes six months of every wallet's entries before reaching June (`Rows Removed by Filter: 95,368` at 100k).
- **Why the planner chooses it:** it costs `ORDER BY id DESC LIMIT 21` as if June's entries were spread evenly through ID order. They are all at the far end, because IDs and timestamps rise together.
- **What didn't work:** an experimental `(ledger_account_id, created_at)` index was ignored for the same reason. So was rewriting the sort as `ORDER BY ledger_account_id DESC, id DESC`, because PostgreSQL treats a column fixed by equality as constant.
- **What would work:** rewriting the query for date-filtered requests, by turning the date range into an ID range first, through an index on `(ledger_account_id, created_at)`. That is two indexes and a second query shape, for a request that today takes about 40 ms on 2M entries.

**Case 5 (busy wallet, deposits only).**
- **The estimate is wrong:** the planner assumes about 20% of the busy wallet's entries are deposits, because about 20% of all transactions are, and expects to stop early. In this data the merchant received only about 20 deposits in 238k entries. PostgreSQL's statistics, extended ones included, cannot relate columns in two different tables, so the estimate cannot be fixed with `CREATE STATISTICS`.
- **What actually runs:** a lookup into `transactions` for nearly every one of the wallet's entries (`loops=23804`, or 238k at 1M).
- **What would work:** copying the transaction type onto `ledger_entries` when the entry is written, with an index on `(ledger_account_id, transaction_type, id)`. The ledger is append-only, so the copy can never go stale. The cost is a schema change to the core financial table and a third index.

Neither is worth doing before production data shows these filters are used on large wallets. The next section covers how to find out.

## In production

- **Track the query with `pg_stat_statements`** (mean time, buffers read and hit). Alert when the history query's mean or p99 rises, which is the signal that the case 4 or case 5 options are needed.
- **Log slow plans with `auto_explain`** (`log_min_duration = 100ms`). The plan of a slow request then shows which case it was.
- **Vacuum the ledger.** It is append-only, so autovacuum's insert-triggered vacuums keep the visibility map current, and the planner's statistics stay fresh as the table grows.
