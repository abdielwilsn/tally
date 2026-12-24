# Tally

A wallet and transaction service for NGN wallets. Customers receive external deposits, transfer money between wallets and read their transaction history. Every movement of money is recorded in a double-entry ledger that the database itself protects.

Built with Laravel 13, PHP 8.5 and PostgreSQL. All amounts are whole numbers of **kobo** (₦1 = 100 kobo).

- [Setup](#setup)
- [Using the API](#using-the-api)
- [Architecture](#architecture)
- [Database design](#database-design)
- [How it stays correct](#how-it-stays-correct)
- [Reconciliation](#reconciliation)
- [Performance](#performance)
- [Security](#security)
- [Observability](#observability)
- [Production readiness](#production-readiness)
- [Architecture decisions](#architecture-decisions)
- [Known limitations](#known-limitations)
- [AI usage](#ai-usage)
- [Time spent](#time-spent)

## Setup

Use Docker to try it out, or install it directly to work on it.

### With Docker

**You need** Docker with Compose 2.23.1 or newer. PHP, PostgreSQL and a `.env` file are not needed.

```bash
docker compose up --build
```

This builds one image, starts PostgreSQL 19, runs the migrations, then starts the API on http://localhost:8000, the queue worker and the scheduler. If port 8000 is taken, put `APP_PORT=8080` before the command and use that port in the examples.

In another terminal, add demo data. This prints the wallet IDs you need for the [examples](#examples):

```bash
docker compose exec api php artisan db:seed
```

Run any other `php artisan` command from this README the same way: `docker compose exec api php artisan …`. This includes the tests, which use their own database:

```bash
docker compose exec api php artisan test
```

`docker compose logs -f` shows the logs. `docker compose down` stops everything and keeps the data, and `docker compose down --volumes` deletes it too.

The app key and webhook secret are generated while the image is built, so none is stored in the repository. This setup is for local use only. See [Production readiness](#production-readiness) for what a real deployment needs.

### Without Docker

**You need** PHP 8.5 with `pdo_pgsql`, Composer 2 and a running PostgreSQL server. It was developed on PostgreSQL 19.

1. Create the application and test databases:

   ```bash
   createdb tally
   createdb tally_test
   ```

2. Create `.env`, then set `DB_USERNAME` and `DB_PASSWORD` for your PostgreSQL server:

   ```bash
   cp .env.example .env
   ```

3. Generate a webhook secret and set it as `PAYMENTX_WEBHOOK_SECRET` in `.env`:

   ```bash
   php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
   ```

4. Install dependencies, generate the app key and run the migrations:

   ```bash
   composer setup
   ```

5. Add demo data. This prints the wallet IDs you need for the examples below:

   ```bash
   php artisan db:seed
   ```

### Running it without Docker

Run each of these in its own terminal:

| Command | What it does |
|---|---|
| `php artisan serve` | The API, on http://localhost:8000 |
| `php artisan queue:work` | Delivers notifications |
| `php artisan schedule:work` | Re-queues missed notifications (every minute), finishes interrupted webhooks (every 5 minutes) and reconciles the ledger (daily at 02:00) |

### Tests

```bash
php artisan test
```

`composer test` also checks formatting and static types. Tests use the real `tally_test` PostgreSQL database, which is wiped on each run. The concurrency tests start separate PHP processes that compete for the same rows.

### Environment variables

| Variable | Default | Purpose |
|---|---|---|
| `DB_*` | local PostgreSQL | Database connection. `DB_CONNECT_TIMEOUT` is how many seconds to wait for it (5) |
| `MAX_REQUEST_BYTES` | `65536` | Larger request bodies are refused |
| `PAYMENTX_WEBHOOK_SECRET` | none | Shared HMAC secret. While it is empty, every webhook is refused |
| `NOTIFICATIONS_MAX_ATTEMPTS` | `5` | Attempts before a notification is marked `failed` |
| `NOTIFICATIONS_BACKOFF_SECONDS` | `60,300,900,3600` | Wait after each failed attempt |
| `NOTIFICATIONS_LEASE_SECONDS` | `60` | How long a worker owns a notification. Must be longer than the provider's timeout |
| `LOG_STACK` | `single` | `single` writes logs to a file, `stderr` sends them to the terminal or container |
| `LOG_STDERR_STREAM` | `php://stderr` | Where `stderr` logs go. Only a scheduler in a container needs to change it, as [Observability](#observability) explains |

## Using the API

Requests and responses are JSON. Amounts are whole kobo, and results are inside `data`. Customer, wallet and transfer IDs are UUIDs; a history entry's `id` is its ledger entry number.

| Method | Endpoint | Success | Main refusals |
|---|---|---|---|
| POST | `/customers` | 201 | 409 email already used |
| POST | `/wallets` | 201 | 422 unknown customer |
| GET | `/wallets/{id}` | 200 | 404 |
| GET | `/wallets/{id}/balance` | 200 | 404 |
| POST | `/transfers` | 201, or 200 for a retry | 409 reference reused with different details, 422 invalid request or insufficient funds |
| GET | `/transfers/{id}` | 200 | 404 |
| GET | `/wallets/{id}/transactions` | 200 | 404, 422 invalid filter |
| POST | `/webhooks/paymentx` | 200 | 401 bad signature, 409 conflicting details, 422 deposit can't be credited, 503 no secret configured |
| GET | `/health` | 200 | 503 database unavailable |

Every error has a `message` and a stable `code`, with one exception: a signed deposit that can't be credited returns the recorded event, with the cause in `data.reason`. Business refusals use their own, such as `insufficient_funds`. Validation errors use `validation_failed` and list the fields in `errors`. Any endpoint can also return 413 for a body over 64 KB, or 500 with `server_error` and a `correlationId` to quote when reporting it.

Every response has an `X-Correlation-ID` header. Send your own to have it used instead.

### Request fields

| Endpoint | Fields |
|---|---|
| POST `/customers` | `name` (up to 200 characters), `email`. Neither may contain control characters |
| POST `/wallets` | `customerId` |
| POST `/transfers` | `sourceWalletId`, `destinationWalletId`, `amount` (a whole number, at least 1), `reference` (up to 100 letters, digits, `.`, `_`, `:` or `-`; unique per source wallet) |
| GET `/wallets/{id}/transactions` | All optional: `type` (`debit` or `credit`), `transactionType` (`transfer`, `deposit` or `opening_balance`), `from` and `to` (a date, or a date and time with an offset), `minAmount`, `maxAmount`, `limit` (1 to 100, default 20), `cursor` |
| POST `/webhooks/paymentx` | `eventId`, `eventType`, and `data` with `reference`, `walletId`, `amount`, `currency` (`NGN`) and `status` (`successful`). The `X-PaymentX-Signature` header is required |

### Response fields

| Result | Fields |
|---|---|
| Customer | `id`, `name`, `email`, `createdAt` |
| Wallet | `id`, `customerId`, `currency`, `balance`, `createdAt` |
| Balance | `walletId`, `balance`, `currency` |
| Transfer | `id`, `status`, `sourceWalletId`, `destinationWalletId`, `amount`, `currency`, `reference`, `createdAt`. The `Idempotent-Replayed` header says whether this was a retry |
| Transaction history | A list of `id`, `transactionId`, `transactionType`, `type`, `amount`, `balanceAfter`, `currency`, `createdAt`. `meta.nextCursor` fetches the next page and is null on the last one |
| Webhook | `eventId`, `status` (`processed`, `duplicate`, `ignored` or `rejected`), `reason`, `depositTransactionId`, `deliveryCount` |

### Postman

Import [`docs/postman/tally.postman_collection.json`](docs/postman/tally.postman_collection.json) and set its `webhookSecret` variable to your `PAYMENTX_WEBHOOK_SECRET`. With Docker, this prints it:

```bash
docker compose exec api grep PAYMENTX_WEBHOOK_SECRET .env
```

Then run the whole collection, or send the requests one by one from the top. It saves the IDs, signs the deposits and checks every response.

### Examples

Use two wallet IDs printed by `php artisan db:seed`:

```bash
export WALLET_A=<Ada's wallet ID>
export WALLET_B=<Bola's wallet ID>
```

**Transfer ₦50.** Run it twice: the second call returns the original transfer with status 200, and no more money moves.

```bash
curl -i -X POST http://localhost:8000/transfers \
  -H 'Content-Type: application/json' \
  -d "{\"sourceWalletId\":\"$WALLET_A\",\"destinationWalletId\":\"$WALLET_B\",\"amount\":5000,\"reference\":\"TRF-2026-00001\"}"
```

**List money out of a wallet.** `type` is the direction. The other filters are listed above.

```bash
curl "http://localhost:8000/wallets/$WALLET_A/transactions?type=debit&limit=20&minAmount=1000"
```

**Send a signed PaymentX deposit.** Without `--send`, the command prints the signature and a ready-to-run `curl` command instead.

```bash
php artisan paymentx:sign --wallet=$WALLET_A --amount=25000 --reference=DEP-2026-001 --send
```

**Simulate a notification outage and recovery.** The next three sends fail, then the provider recovers.

```bash
php artisan notifications:provider flaky --failures=3
```

## Architecture

The application is a modular monolith. Each folder in [`modules`](modules) owns its routes, rules and data access, and dependencies run one way only. `app` holds only what the modules share, and the two performance commands.

| Module | Responsibility | Depends on |
|---|---|---|
| Ledger | Accounts, transactions and entries. The only code that moves money | nothing |
| Customers | Customer records | nothing |
| Wallets | Wallets, balances and transaction history | Customers, Ledger |
| Transfers | Transfer rules and idempotency | Wallets, Ledger, Notifications |
| Webhooks | Checks, records and recovers PaymentX events, then passes each to its handler | nothing |
| Deposits | Handles deposit events: validates them and credits the wallet once | Wallets, Ledger, Notifications, Webhooks |
| Notifications | Outbox, delivery and the simulated provider | reads transactions only |
| Reconciliation | Read-only consistency checks | reads all tables through SQL |
| Health | Says whether the application and database are up | nothing |

[`tests/Unit/ArchitectureTest.php`](tests/Unit/ArchitectureTest.php) enforces these boundaries. For example, the build fails if anything other than Transfers, Deposits or the ledger itself uses `LedgerPoster`.

## Database design

A **wallet** says who owns the money. The **ledger** says what happened to it.

```mermaid
erDiagram
    customers ||--o{ wallets : owns
    wallets |o--o| ledger_accounts : "has its balance in"
    ledger_accounts ||--o{ ledger_entries : "is changed by"
    transactions ||--|{ ledger_entries : "is made of"
    wallets ||--o{ transfers : "is source of"
    wallets ||--o{ transfers : "is destination of"
    transactions ||--o| transfers : "is detailed by"
    wallets ||--o{ notifications : "is notified by"
    transactions ||--o{ notifications : triggers
    wallets ||--o{ deposits : receives
    transactions ||--o| deposits : "is detailed by"
    deposits |o--o{ webhook_events : "is reported by"

    customers {
        uuid id PK
        varchar name
        varchar email UK "unique ignoring case"
    }
    wallets {
        uuid id PK
        uuid customer_id FK
        char currency "always NGN"
    }
    ledger_accounts {
        uuid id PK
        varchar kind "customer_wallet or system"
        uuid wallet_id FK, UK "empty for system accounts"
        varchar system_code UK "empty for wallets"
        bigint balance "kobo, never negative for a wallet"
    }
    transactions {
        uuid id PK
        varchar type "transfer, deposit or opening_balance"
        bigint amount "kobo, above zero"
        varchar correlation_id
        timestamptz created_at
    }
    ledger_entries {
        bigint id PK
        uuid transaction_id FK
        uuid ledger_account_id FK
        varchar direction "debit or credit"
        bigint amount "kobo, above zero"
        bigint balance_after
        timestamptz created_at
    }
    transfers {
        uuid transaction_id PK, FK
        uuid source_wallet_id FK
        uuid destination_wallet_id FK
        varchar reference "unique per source wallet"
        char request_hash "detects a changed retry"
    }
    deposits {
        uuid transaction_id PK, FK
        varchar provider
        varchar provider_reference "unique per provider"
        uuid wallet_id FK
        bigint amount
    }
    webhook_events {
        uuid id PK
        varchar provider
        varchar event_id "unique per provider"
        jsonb payload
        varchar status "received, processed, duplicate, rejected or ignored"
        varchar outcome_reason
        uuid deposit_transaction_id FK "empty unless a deposit matched"
        int delivery_count
    }
    notifications {
        uuid id PK "also the provider's idempotency key"
        uuid transaction_id FK
        uuid wallet_id FK
        varchar direction "debit or credit"
        varchar status "pending, delivered or failed"
        int attempts
        timestamptz next_attempt_at
    }
```

The diagram leaves out some timestamps and minor columns; the [migrations](database/migrations) are the full definition. Three kinds of table are not shown because nothing links to them: Laravel's queue (`jobs`, `failed_jobs`), its cache, and `simulated_provider_receipts`, which stands in for the notification provider's own storage.

### How money is recorded

Each transaction debits one account and credits another by the same amount. An account's balance is its credits minus its debits.

| Event | Debit | Credit |
|---|---|---|
| A sends money to B | Wallet A | Wallet B |
| PaymentX deposit to A | `paymentx_clearing` | Wallet A |
| Opening balance (demo and test data) | `opening_balance` | Wallet A |

`paymentx_clearing` and `opening_balance` are system accounts, and they are allowed to go negative. A clearing balance of −25,000 means PaymentX owes us 25,000 kobo. Because each debit has a matching credit, **all balances always add up to zero**.

### Rules the database enforces

The diagram can't show these. They hold even if application code has a bug or someone runs SQL by hand.

| Rule | How |
|---|---|
| Wallet balances never go negative | Check constraint on `ledger_accounts` |
| Debits equal credits, and both equal the transaction amount | Trigger that runs at commit |
| Transactions, entries, transfers and deposits can't be changed or deleted | Append-only triggers |
| Customers, wallets, accounts, webhook events and notifications can't be deleted | Triggers, and `ON DELETE RESTRICT` on every foreign key |
| A new account starts at zero, and only its balance can change | Triggers |
| A transfer reference is used once per source wallet | Unique constraint |
| A PaymentX deposit is credited once | Unique constraint on provider and reference |
| A wallet can't transfer to itself, amounts are above zero, currency is NGN | Check constraints |

## How it stays correct

### Transfers

[`InitiateTransfer`](modules/Transfers/Actions/InitiateTransfer.php) does everything in one database transaction:

1. **Lock both ledger accounts**, always in ID order. Transfers from A to B and from B to A then queue behind each other instead of deadlocking.
2. **Look for an earlier transfer** with the same source wallet and reference. If the details match, return it. If they differ, refuse with a 409.
3. **Check funds** against the locked balance.
4. **Write everything**: the transaction, both entries, both balances, the transfer and the notifications.

| Scenario | What happens |
|---|---|
| Timeout, then a retry | The original transfer is returned |
| Two transfers of 7,000 from a wallet with 10,000 | The second waits, sees 3,000 and is refused |
| Identical requests at the same moment | The second waits, then returns the first one's transfer |
| Crash between debit and credit | PostgreSQL rolls everything back |

A transfer refused for insufficient funds is not stored, so the same reference can be retried once the wallet is funded.

### Webhooks

[`ReceivePaymentXEvent`](modules/Webhooks/Actions/ReceivePaymentXEvent.php) works in two steps:

1. **Record the event** and commit it, so a crash later still leaves a trace.
2. **Decide it once**, in a second transaction that locks the event and runs the handler for its type. For `deposit.success` that is [`CreditPaymentXDeposit`](modules/Deposits/Actions/CreditPaymentXDeposit.php), which credits the wallet. Either both the credit and the outcome are saved, or neither is.

The Webhooks module never calls Deposits. A new event type needs a class that implements [`PaymentXEventHandler`](modules/Webhooks/Handling/PaymentXEventHandler.php), tagged in its module's service provider. An event type without a handler is recorded as `ignored`.

If the app crashes between the steps, the event stays `received`. PaymentX's next delivery finishes it, or `paymentx:reprocess-stuck` does. A different event ID for a deposit that was already credited is marked `duplicate`. The same reference with a different amount or wallet is `rejected`, and the event links to the deposit it conflicts with.

### Notifications

Notifications are written to an outbox table in the same transaction as the money, so they exist exactly when the transaction does. Workers deliver them afterwards, and a provider outage never affects a transfer or deposit.

**Delivery is at least once.** Each notification has a permanent ID that the provider uses to ignore repeats.

| Failure | What happens |
|---|---|
| The job can't be queued after commit | The scheduler finds the pending row and queues it |
| A worker crashes before sending | Its lease expires and another worker sends it |
| The provider accepts, then the worker crashes | It is sent again with the same ID, and the provider ignores the repeat |
| Several workers pick the same job | One atomic update lets only one of them claim it |
| It keeps failing, or keeps crashing its worker | After the maximum attempts it is marked `failed` and logged. `notifications:retry-failed` tries again |

**What remains:**

- **A message can arrive twice** if a real provider ignores our ID. A crash can cause this, and so can a provider call that outlasts the 60-second lease, because another worker then sends it again.
- **`failed` means delivery was never confirmed.** If the worker died on its last attempt, the provider may already have the notification. Retrying is safe, because the ID stays the same.
- **Order is not guaranteed.** A later transaction's notification can arrive before an earlier one.
- **Retries need the scheduler.** While it is not running, retries and missed notifications wait. If it is killed mid-run, they can wait up to five minutes more.

## Reconciliation

```bash
php artisan ledger:reconcile
```

This read-only command recalculates each balance from its entries and compares it with the stored one. It also looks for:

- transactions without a matching debit and credit
- broken running balances
- transfers or deposits that are missing, or disagree with the ledger
- deposits that differ from what PaymentX sent, or were received but never processed
- totals that don't add up across the whole ledger

It reports opening balances, deposits and transfers separately, and exits with code 1 if anything is wrong. Add `--format=json` for a machine-readable report. It never changes data: a person should find the cause before any money moves.

To see it catch problems, corrupt some demo data on purpose, then run it again. **This can't be undone**, because financial rows can't be deleted. `php artisan migrate:fresh --seed` wipes the database and starts over.

```bash
php artisan db:seed --class=ReconciliationDiscrepancySeeder
```

## Performance

`php artisan perf:seed-history` generates 100,000 consistent transactions, and `php artisan perf:explain-history` measures the history query. Use a separate database, as described in [`docs/performance.md`](docs/performance.md).

- **Problem:** for a typical wallet, PostgreSQL read through other wallets' entries to find the newest page.
- **Fix:** an index on `ledger_entries (ledger_account_id, id)`.
- **Result:** a typical wallet's first page went from 0.857 ms to 0.022 ms, and from 476 to 108 blocks read.
- **Not fixed:** filtering a very busy wallet by an old date range or by transaction type. The write-up explains why and what would help.

## Security

- **Webhooks:** the HMAC-SHA256 signature is checked against the raw body in constant time, before anything else reads the request.
- **Amounts:** only positive JSON integers are accepted. `"5000"`, `50.5` and `5000.0` are refused, and so is a deposit above ₦1 trillion.
- **Request limits:** bodies over 64 KB are refused before anything parses them, and history pages hold at most 100 entries.
- **SQL injection:** values from requests are always passed as bound parameters.
- **Secrets:** they come from environment variables, and `.env` is not committed.
- **Logs:** they contain IDs and references, never names, emails, request bodies or signatures. Failed queries are logged with `?` in place of their values, and the row values PostgreSQL adds to its errors are removed.
- **Errors:** an unexpected failure returns a generic 500, and its cause goes only to the logs. Set `APP_DEBUG=false` outside local development, because with it on, error responses include SQL and stack traces.

**Rate limiting belongs in the API gateway.** This service only sees the gateway's IP address, so a limit here would treat all customers as one caller.

**Authorisation is not implemented.** The assessment places customer endpoints behind a trusted authentication layer. In production, that layer would supply the customer's identity, and each request would be checked before its action runs:

- **Opening a wallet:** `customerId` must be the customer's own ID.
- **Reading a wallet, balance or history:** `wallets.customer_id` must match the customer.
- **Making a transfer:** the customer must own the source wallet. The destination can belong to anyone.
- **Reading a transfer:** the customer must own one of its two wallets.

A failed check should return 404, so that callers can't discover which wallets exist.

## Observability

**One ID per request.** The `X-Correlation-ID` in the response is also on every log line for that request, on the ledger transaction or webhook event it created, and on its notifications, including later retries.

**Structured logs.** Each line of `storage/logs/laravel.log` is one JSON object. Set `LOG_STACK=stderr` to send them to a container platform instead, as the Docker setup does. Then start the scheduler with `LOG_STDERR_STREAM=php://fd/3 php artisan schedule:work 3>&2`, because Laravel discards what scheduled commands print. A completed transfer looks like this, without its timestamp fields:

```json
{"message":"Completed a transfer.","context":{"transaction_id":"01a2…","reference":"TRF-2026-00001","source_wallet_id":"01a2…","destination_wallet_id":"01a2…"},"level_name":"INFO","extra":{"correlation_id":"01a2…"}}
```

To follow one request:

```bash
grep 'the-correlation-id' storage/logs/laravel.log
```

With Docker, this searches the API, worker and scheduler together:

```bash
docker compose logs | grep 'the-correlation-id'
```

To find a payment, search for its transfer reference, or for PaymentX's deposit reference or event ID. The line you find has the correlation ID.

| Logged | Level |
|---|---|
| Completed and repeated transfers, handled and recovered webhook events, delivered notifications, business refusals | info |
| Rejected deposits, bad signatures, reused event IDs, notifications that couldn't be queued, notification attempts that will be retried | warning |
| Unexpected exceptions, failed background jobs, webhook events that couldn't be recovered, notifications that ran out of attempts, reconciliation discrepancies | error |
| Missing webhook secret | critical |

**Health.** `GET /health` runs a query and returns 503 if the database doesn't answer. `GET /up` only shows that the application is running. Use `/health` to decide where to send traffic, and `/up` to decide whether to restart a process: restarting it won't fix a database outage.

The [metrics and alerts](#production-readiness) to add before launch are under production readiness.

## Production readiness

These are plans. None of them has been load-tested.

**Reaching 1,000 transactions per second**
1. Load-test first to find the real limit.
2. Remove the known bottleneck: every deposit locks the single `paymentx_clearing` row, so deposits run one at a time. Splitting it into several accounts, or calculating its balance from entries, fixes that. Very busy wallets have the same limit.
3. Move the queue and cache from PostgreSQL to Redis. The outbox stays in PostgreSQL.
4. Serve transaction history from a read replica. Balance checks for transfers stay on the primary.
5. Partition `ledger_entries` when its size becomes a problem.

**Several app and worker instances.** The app keeps no state in memory, and correctness comes from database locks, so instances can be added freely. Run one scheduler, or add `onOneServer()` to its tasks.

**Connection exhaustion.** Put PgBouncer in transaction mode in front of PostgreSQL, cap the number of PHP processes, and set `lock_timeout` and `statement_timeout` so that stuck requests fail quickly. Clients can safely retry with the same reference. With PHP, transaction mode needs PgBouncer 1.21 or newer with `max_prepared_statements` above zero, and libpq 17 or newer. Without them, [prepared statements can fail](https://www.pgbouncer.org/faq.html).

**Schema changes.** Add first, deploy code that works with both versions, and remove later. Build indexes with `CONCURRENTLY`, and add constraints as `NOT VALID` before validating them. Laravel's destructive commands are already blocked in production.

**Recovery.** An app crash needs no repair: open transactions roll back, and the scheduler picks up unfinished webhooks and notifications. For the database, use a synchronous standby and continuous WAL backups with tested restores. After any restore, run `ledger:reconcile` and compare deposits with PaymentX's records.

**Investigating a discrepancy.** Start from the reconciliation report, then replay the account's entries in ID order to find where `balance_after` first goes wrong. Follow the transaction to its transfer or webhook event. Correct it with a new balancing transaction, never by editing a row.

**Securing it.** Run the app as a database role that doesn't own the tables, so that it can't disable the triggers. Set `log_error_verbosity = terse` in PostgreSQL, because its own log also records row values. Use TLS, keep secrets in a secret manager, rotate the webhook secret and add rate limits.

**Metrics and alerts**

| Watch | Alert when |
|---|---|
| `/health` | Failing for over a minute |
| Log lines at `error` or above | Any |
| Reconciliation result | Any discrepancy, or the daily run did not happen |
| Webhook events in `received` | Any is older than 10 minutes |
| Webhook rejections and bad signatures | Sudden rise |
| Failed notifications, and age of the oldest pending one | Any failed, or pending for over 15 minutes |
| Transfer error rate and p99 latency | Above the agreed target |
| Lock waits, deadlocks and connections in use | Any deadlock, or connections above 80% |
| Replication lag and backup age | Above the recovery target |

## Architecture decisions

### 1. Store the balance alongside the ledger

- **Problem:** transfers need a balance that is fast to read and safe to check under concurrency.
- **Alternatives:** add up the entries on every read. Nothing can drift, but it slows down as history grows and still needs something to lock.
- **Decision:** keep a balance on `ledger_accounts`, updated in the same transaction as the entries.
- **Why:** that one row is what we read, what we lock, and what the non-negative constraint protects.
- **Trade-off:** the stored balance could drift from the entries if someone changes it by hand. Reconciliation detects this, but the database doesn't prevent it.

### 2. One table for debits and credits

- **Problem:** each transfer needs a debit record and a credit record.
- **Alternatives:** separate `debits` and `credits` tables.
- **Decision:** one `ledger_entries` table with a `direction` column.
- **Why:** they are the same kind of record in opposite directions. One table gives each account a single ordered history, and lets a unique constraint stop an account being both debited and credited in one transaction.
- **Trade-off:** every query must take `direction` into account when adding up amounts.

### 3. Lock rows in a fixed order

- **Problem:** simultaneous transfers must not overspend or deadlock.
- **Alternatives:** serializable isolation, or version numbers with retries. Both make callers retry when a wallet is busy.
- **Decision:** `SELECT … FOR UPDATE` on both accounts, in ID order.
- **Why:** requests wait briefly instead of failing, and the behaviour is easy to explain and test.
- **Trade-off:** transfers on the same wallet run one at a time, which limits very busy wallets.

### 4. Keep the notification outbox in PostgreSQL

- **Problem:** a committed transaction must never lose its notifications.
- **Alternatives:** publish straight to Redis or RabbitMQ. A crash between the commit and the publish would lose the message.
- **Decision:** write notifications in the same transaction, then deliver them from a queue.
- **Why:** the notification and the money are saved together, with no extra infrastructure to run.
- **Trade-off:** more database writes, and delivery can happen more than once.

## Known limitations

Nothing the assessment requires is missing. These are its limits, and what I would do about them.

**With more time, in this order**

1. **Split the PaymentX clearing account.** Every deposit locks its one row, so deposits run one at a time. This is the first limit on growth.
2. **Add refunds and reversals.** Correcting a mistake needs a new transaction type, and there isn't one yet.
3. **Check who owns each wallet,** once the authentication layer passes on the customer's identity. The rules are under [Security](#security).
4. **Speed up two history filters for very busy wallets:** an old date range, and the transaction type. [`docs/performance.md`](docs/performance.md) has the options.
5. **Save the second payload when a webhook event ID is reused with different data.** It is refused with a 409, but only the logs show it.

**Technical debt**

- `webhook_events` can only link to a deposit, and some of its reasons are about deposits. Another event type that moves money needs a more general link and an updated reconciliation check.
- Deposits finished by `paymentx:reprocess-stuck` have no correlation ID of their own. The webhook event that links to them has it.
- If the daily reconciliation is killed mid-run, its scheduler lock lasts 24 hours, so the next day's run can be skipped. Running `ledger:reconcile` by hand still works.

**Known weaknesses**

- Reconciliation compares our own records with each other and with the events PaymentX sent. It cannot find a payment PaymentX took but never told us about. In production I would also match deposits by reference against PaymentX's settlement report every day.
- The scaling plan is not load-tested, and the performance figures come from one laptop.
- A rejected event is final. If its wallet is created later, PaymentX must send a new event ID.
- Timestamps are stored to the second. Ordering uses entry IDs, so it is not affected.

**Assumptions**

- Customer endpoints sit behind a trusted authentication layer, and an API gateway limits how fast customers can call them.
- IDs are UUIDs. Values like `wallet-001` in the assessment are treated as examples.
- `type` in the history filter means `debit` or `credit`, as in the assessment's example. The kind of transaction is `transactionType`.
- No single deposit is above ₦1 trillion. The limit stops one mistaken amount from overflowing a balance.
- Opening balances exist only for demo data, tests and migrating from another system. Wallets created through the API start at zero.

## AI usage



I used Claude Code. It suggested designs and wrote most of the code, tests and documentation. I made the decisions, questioned anything I wasn't sure about, and tested the result.

**What I decided or changed**

- **A modular monolith.** I raised the idea, then chose the version whose boundaries are enforced by tests.
- **Correctness before speed.** I challenged keeping debits and credits in one table, and asked for whatever keeps the money correct, not whatever is fastest. One table won on those terms: see [decision 2](#2-one-table-for-debits-and-credits).
- **Money rules in PostgreSQL, not only in the code.** I decided to keep them there, even though most need raw SQL that Laravel's schema builder can't express. A bug in the code still can't overdraw a wallet or unbalance the ledger.
- **Money as whole kobo.** The assessment asks for minor units. I chose whole numbers in `bigint` columns over decimals, because PostgreSQL and PHP both handle them exactly.
- **Webhooks as their own module.** They were first built inside Deposits. I had them split out, because PaymentX events don't have to be deposits.
- **A simpler, clearer project.** I had the generated OpenAPI documentation removed, the modules moved out of `app`, logic moved from console commands into actions, vague names replaced, and Docker Compose added.

**What I caught**

- **The same bug in two places.** I asked how sign-up and transfers handle database errors. Sign-up reported any uniqueness error as "email already registered", and transfers reported it as a reused reference. Either could have hidden a real fault. Both now check the cause first.


**What testing caught**

- The performance data generator created deposits without their webhook events. Reconciliation flagged all 19,901 of them.
- A NUL character in a customer's email was accepted, and the database silently stored only the text before it.
- In Docker, the scheduler's error details never reached the logs. The first fix passed every test but still logged nothing in a real container, so both the fix and its test were replaced.

**How I checked the work**

- I went through the brief one task at a time, had each requirement checked against the running application, and had the gaps fixed.
- I ran the performance exercise, a notification outage and recovery, and a reconciliation of deliberately damaged records myself.
- Money and concurrency tests use a real PostgreSQL database, with separate processes competing for the same rows.
- 47 rules were broken on purpose, one at a time, to see whether a test noticed. 46 were caught. The last is a backup check that the locking makes unreachable.

## Time spent



About 11.8 hours, over 23 and 24 December.

| Work | Hours |
|---|---|
| Project setup | 0.5 |
| Architecture and database design | 0.5 |
| Customers, wallets, ledger and transfers | 1 |
| Deposits and webhooks | 1.75 |
| Notifications | 0.25 |
| Transaction history and performance | 0.5 |
| Reconciliation | 0.25 |
| Diagram and README | 0.75 |
| Refactoring and module boundaries | 0.75 |
| Requirements review, observability, Docker and fixes | 1 |
| Final task-by-task review, fixes and tests | 1.8 |
| Reading the brief, going through the code and testing it myself | 2.75 |
