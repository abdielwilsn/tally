<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| These tests exercise guarantees enforced by PostgreSQL itself (constraints
| and triggers), independent of application code. Records are inserted with
| raw queries on purpose: the point is that the database refuses bad writes
| no matter which code path issues them.
|
| Each test runs inside RefreshDatabase's transaction, which is rolled back
| and never committed. "SET CONSTRAINTS ALL IMMEDIATE" forces the deferred
| balance check to run at that point instead of at COMMIT.
*/

/**
 * @return array{customer_id: string, wallet_id: string, account_id: string}
 */
function integrityWallet(): array
{
    $customerId = (string) Str::uuid7();
    $walletId = (string) Str::uuid7();
    $accountId = (string) Str::uuid7();

    DB::table('customers')->insert(['id' => $customerId, 'name' => 'Ada Obi', 'email' => "{$customerId}@example.test"]);
    DB::table('wallets')->insert(['id' => $walletId, 'customer_id' => $customerId]);
    DB::table('ledger_accounts')->insert(['id' => $accountId, 'kind' => 'customer_wallet', 'wallet_id' => $walletId]);

    return ['customer_id' => $customerId, 'wallet_id' => $walletId, 'account_id' => $accountId];
}

function integritySystemAccountId(string $code): string
{
    return DB::table('ledger_accounts')->where('system_code', $code)->value('id');
}

/**
 * @param  list<array{account: string, direction: string, amount: int}>  $entries
 */
function integrityTransaction(int $amount, array $entries, string $type = 'deposit'): string
{
    $transactionId = (string) Str::uuid7();

    DB::table('transactions')->insert(['id' => $transactionId, 'type' => $type, 'amount' => $amount]);

    foreach ($entries as $entry) {
        DB::table('ledger_entries')->insert([
            'transaction_id' => $transactionId,
            'ledger_account_id' => $entry['account'],
            'direction' => $entry['direction'],
            'amount' => $entry['amount'],
            'balance_after' => 0,
        ]);
    }

    return $transactionId;
}

function integrityCheckDeferredConstraints(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

it('seeds the paymentx clearing and opening balance system accounts at zero', function () {
    expect(DB::table('ledger_accounts')->where('kind', 'system')->orderBy('system_code')->pluck('balance', 'system_code')->all())
        ->toBe(['opening_balance' => 0, 'paymentx_clearing' => 0]);
});

it('rejects a negative balance on a customer wallet account', function () {
    $wallet = integrityWallet();

    expect(fn () => DB::table('ledger_accounts')->where('id', $wallet['account_id'])->update(['balance' => -1]))
        ->toThrow(QueryException::class, 'ledger_accounts_balance_non_negative_check');
});

it('allows a system account to go negative', function () {
    $clearingId = integritySystemAccountId('paymentx_clearing');

    DB::table('ledger_accounts')->where('id', $clearingId)->update(['balance' => -25000]);

    $this->assertDatabaseHas('ledger_accounts', ['id' => $clearingId, 'balance' => -25000]);
});

it('rejects a ledger account that opens with a non-zero balance', function () {
    $wallet = integrityWallet();
    DB::table('wallets')->insert(['id' => $walletId = (string) Str::uuid7(), 'customer_id' => $wallet['customer_id']]);

    expect(fn () => DB::table('ledger_accounts')->insert([
        'id' => (string) Str::uuid7(), 'kind' => 'customer_wallet', 'wallet_id' => $walletId, 'balance' => 5000,
    ]))->toThrow(QueryException::class, 'must open with a zero balance');
});

it('rejects a customer wallet account without a wallet', function () {
    expect(fn () => DB::table('ledger_accounts')->insert(['id' => (string) Str::uuid7(), 'kind' => 'customer_wallet']))
        ->toThrow(QueryException::class, 'ledger_accounts_kind_check');
});

it('rejects changes to a ledger account other than its balance', function () {
    $wallet = integrityWallet();
    $otherWallet = integrityWallet();

    expect(fn () => DB::table('ledger_accounts')->where('id', $wallet['account_id'])->update(['wallet_id' => $otherWallet['wallet_id']]))
        ->toThrow(QueryException::class, 'Only the balance of ledger account');
});

it('rejects moving a wallet to another customer', function () {
    $wallet = integrityWallet();
    $otherWallet = integrityWallet();

    expect(fn () => DB::table('wallets')->where('id', $wallet['wallet_id'])->update(['customer_id' => $otherWallet['customer_id']]))
        ->toThrow(QueryException::class, 'Ownership and currency of wallet');
});

it('rejects a currency other than NGN', function (string $table) {
    $wallet = integrityWallet();

    $insert = match ($table) {
        'wallets' => fn () => DB::table('wallets')->insert(['id' => (string) Str::uuid7(), 'customer_id' => $wallet['customer_id'], 'currency' => 'USD']),
        'transactions' => fn () => DB::table('transactions')->insert(['id' => (string) Str::uuid7(), 'type' => 'deposit', 'amount' => 100, 'currency' => 'USD']),
    };

    expect($insert)->toThrow(QueryException::class, "{$table}_currency_check");
})->with(['wallets', 'transactions']);

it('rejects a non-positive transaction amount', function (int $amount) {
    expect(fn () => DB::table('transactions')->insert(['id' => (string) Str::uuid7(), 'type' => 'deposit', 'amount' => $amount]))
        ->toThrow(QueryException::class, 'transactions_amount_positive_check');
})->with([0, -5000]);

it('treats customer emails as unique regardless of case', function () {
    DB::table('customers')->insert(['id' => (string) Str::uuid7(), 'name' => 'Ada', 'email' => 'ada@example.test']);

    expect(fn () => DB::table('customers')->insert(['id' => (string) Str::uuid7(), 'name' => 'Ada', 'email' => 'ADA@Example.test']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('accepts a transaction whose debits and credits both equal its amount', function () {
    $wallet = integrityWallet();

    $transactionId = integrityTransaction(25000, [
        ['account' => integritySystemAccountId('paymentx_clearing'), 'direction' => 'debit', 'amount' => 25000],
        ['account' => $wallet['account_id'], 'direction' => 'credit', 'amount' => 25000],
    ]);
    integrityCheckDeferredConstraints();

    expect(DB::table('ledger_entries')->where('transaction_id', $transactionId)->count())->toBe(2);
});

it('rejects an unbalanced transaction when it is committed', function (array $directions, array $amounts) {
    $wallet = integrityWallet();
    $clearingId = integritySystemAccountId('paymentx_clearing');

    integrityTransaction(25000, [
        ['account' => $clearingId, 'direction' => $directions[0], 'amount' => $amounts[0]],
        ['account' => $wallet['account_id'], 'direction' => $directions[1], 'amount' => $amounts[1]],
    ]);

    expect(fn () => integrityCheckDeferredConstraints())->toThrow(QueryException::class, 'is unbalanced');
})->with([
    'debit larger than credit' => [['debit', 'credit'], [25000, 20000]],
    'two credits, no debit' => [['credit', 'credit'], [25000, 25000]],
    'entries disagree with the transaction amount' => [['debit', 'credit'], [5000, 5000]],
]);

it('rejects a transaction with only one ledger entry', function () {
    $wallet = integrityWallet();

    integrityTransaction(25000, [['account' => $wallet['account_id'], 'direction' => 'credit', 'amount' => 25000]]);

    expect(fn () => integrityCheckDeferredConstraints())->toThrow(QueryException::class, 'is unbalanced');
});

it('rejects a transaction with no ledger entries', function () {
    integrityTransaction(25000, []);

    expect(fn () => integrityCheckDeferredConstraints())->toThrow(QueryException::class, 'is unbalanced');
});

it('rejects updating or deleting a financial record', function (string $table, string $operation) {
    $wallet = integrityWallet();
    $transactionId = integrityTransaction(25000, [
        ['account' => integritySystemAccountId('paymentx_clearing'), 'direction' => 'debit', 'amount' => 25000],
        ['account' => $wallet['account_id'], 'direction' => 'credit', 'amount' => 25000],
    ]);
    integrityCheckDeferredConstraints();

    $query = DB::table($table)->where($table === 'transactions' ? 'id' : 'transaction_id', $transactionId);

    expect(fn () => $operation === 'update' ? $query->update(['amount' => 1]) : $query->delete())
        ->toThrow(QueryException::class, strtoupper($operation)." on {$table} is not allowed");
})->with(['transactions', 'ledger_entries'])->with(['update', 'delete']);

it('rejects deleting a customer, wallet or ledger account', function (string $table, string $key) {
    $wallet = integrityWallet();

    expect(fn () => DB::table($table)->where('id', $wallet[$key])->delete())
        ->toThrow(QueryException::class, "DELETE on {$table} is not allowed");
})->with([
    ['customers', 'customer_id'],
    ['wallets', 'wallet_id'],
    ['ledger_accounts', 'account_id'],
]);

it('rejects truncating a financial table', function (string $table) {
    expect(fn () => DB::statement("TRUNCATE {$table} CASCADE"))
        ->toThrow(QueryException::class, "TRUNCATE on {$table} is not allowed");
})->with(['transactions', 'ledger_entries', 'ledger_accounts']);

it('rejects a transfer to the same wallet', function () {
    $wallet = integrityWallet();
    $transactionId = integrityTransaction(5000, [], 'transfer');

    expect(fn () => DB::table('transfers')->insert([
        'transaction_id' => $transactionId,
        'source_wallet_id' => $wallet['wallet_id'],
        'destination_wallet_id' => $wallet['wallet_id'],
        'reference' => 'TRF-2026-00001',
        'request_hash' => str_repeat('a', 64),
    ]))->toThrow(QueryException::class, 'transfers_distinct_wallets_check');
});

it('rejects reusing a transfer reference from the same source wallet', function () {
    $source = integrityWallet();
    $destination = integrityWallet();
    $transfer = fn (): bool => DB::table('transfers')->insert([
        'transaction_id' => integrityTransaction(5000, [], 'transfer'),
        'source_wallet_id' => $source['wallet_id'],
        'destination_wallet_id' => $destination['wallet_id'],
        'reference' => 'TRF-2026-00001',
        'request_hash' => str_repeat('a', 64),
    ]);
    $transfer();

    expect($transfer)->toThrow(UniqueConstraintViolationException::class);
});

it('allows the same transfer reference from different source wallets', function () {
    $destination = integrityWallet();

    foreach ([integrityWallet(), integrityWallet()] as $source) {
        DB::table('transfers')->insert([
            'transaction_id' => integrityTransaction(5000, [], 'transfer'),
            'source_wallet_id' => $source['wallet_id'],
            'destination_wallet_id' => $destination['wallet_id'],
            'reference' => 'TRF-2026-00001',
            'request_hash' => str_repeat('a', 64),
        ]);
    }

    expect(DB::table('transfers')->where('reference', 'TRF-2026-00001')->count())->toBe(2);
});

it('rejects a second deposit with the same provider reference', function () {
    $wallet = integrityWallet();
    $deposit = fn (): bool => DB::table('deposits')->insert([
        'transaction_id' => integrityTransaction(25000, []),
        'provider' => 'paymentx',
        'provider_reference' => 'DEP-2026-001',
        'wallet_id' => $wallet['wallet_id'],
        'amount' => 25000,
        'currency' => 'NGN',
    ]);
    $deposit();

    expect($deposit)->toThrow(UniqueConstraintViolationException::class);
});

it('rejects a second webhook event with the same event id', function () {
    $event = fn (): bool => DB::table('webhook_events')->insert([
        'id' => (string) Str::uuid7(),
        'provider' => 'paymentx',
        'event_id' => 'evt-001',
        'event_type' => 'deposit.success',
        'payload' => '{}',
        'payload_hash' => str_repeat('b', 64),
    ]);
    $event();

    expect($event)->toThrow(UniqueConstraintViolationException::class);
});
