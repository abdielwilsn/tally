<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Ledger\Enums\SystemAccount;
use Modules\Ledger\Enums\TransactionType;
use Modules\Ledger\LedgerPoster;
use Modules\Ledger\Models\LedgerAccount;
use Modules\Ledger\Models\Transaction;
use Modules\Reconciliation\Actions\GenerateReconciliationReport;
use Modules\Reconciliation\Reports\ReconciliationReport;
use Modules\Transfers\Actions\InitiateTransfer;
use Modules\Wallets\Models\Wallet;
use Modules\Webhooks\Actions\ReceivePaymentXEvent;

beforeEach(function () {
    Bus::fake();
});

function reconcile(?string $walletId = null, bool $includeConsistentWallets = false, int $limit = 100): ReconciliationReport
{
    return app(GenerateReconciliationReport::class)->handle($walletId, $includeConsistentWallets, $limit);
}

/**
 * @return array{check: string, description: string, count: int, examples: list<array{transactionId: string|null, walletId: string|null, detail: string}>}|null
 */
function issue(ReconciliationReport $report, string $check): ?array
{
    return collect($report->issues)->firstWhere('check', $check);
}

/**
 * Posts a balanced ledger transaction with none of the records the application writes alongside it.
 */
function postBareTransaction(TransactionType $type, int $amount, string $debitAccountId, string $creditAccountId): Transaction
{
    return DB::transaction(fn (): Transaction => app(LedgerPoster::class)->postTransaction($type, $amount, $debitAccountId, $creditAccountId));
}

/**
 * Two funded wallets, a transfer between them and a PaymentX deposit: one of each transaction type,
 * all written by the application itself.
 *
 * @return array{source: Wallet, destination: Wallet}
 */
function consistentLedger(): array
{
    $source = Wallet::factory()->withBalance(100000)->create();
    $destination = Wallet::factory()->withBalance(20000)->create();
    app(InitiateTransfer::class)->handle($source->id, $destination->id, 30000, 'TRF-1');
    app(ReceivePaymentXEvent::class)->handle([
        'eventId' => 'evt-1',
        'eventType' => 'deposit.success',
        'data' => ['reference' => 'DEP-1', 'walletId' => $destination->id, 'amount' => 25000, 'currency' => 'NGN', 'status' => 'successful'],
    ]);

    return ['source' => $source, 'destination' => $destination];
}

it('finds nothing wrong with records written by the application', function () {
    consistentLedger();

    $report = reconcile();

    expect($report->isConsistent())->toBeTrue()
        ->and($report->toArray()['status'])->toBe('consistent')
        ->and($report->wallets)->toBe([])
        ->and($report->issues)->toBe([])
        ->and($report->totals)->toBe([
            'openingBalances' => ['count' => 2, 'amount' => 120000],
            'deposits' => ['count' => 1, 'amount' => 25000],
            'transfers' => ['count' => 1, 'amount' => 30000],
            'walletsChecked' => 2,
        ])
        ->and(collect($report->invariants)->pluck('status')->unique()->all())->toBe(['consistent']);
});

it('lists every wallet with its expected balance on request', function () {
    ['source' => $source, 'destination' => $destination] = consistentLedger();

    $wallets = collect(reconcile(includeConsistentWallets: true)->wallets)->keyBy('walletId');

    expect($wallets[$source->id])->toBe(['walletId' => $source->id, 'recordedBalance' => 70000, 'expectedBalance' => 70000, 'difference' => 0, 'status' => 'consistent'])
        ->and($wallets[$destination->id]['expectedBalance'])->toBe(75000);
});

it('reports a balance changed outside the ledger without correcting it', function () {
    ['source' => $source] = consistentLedger();
    DB::table('ledger_accounts')->where('wallet_id', $source->id)->increment('balance', 5000);

    $report = reconcile();

    expect($report->wallets)->toBe([['walletId' => $source->id, 'recordedBalance' => 75000, 'expectedBalance' => 70000, 'difference' => 5000, 'status' => 'discrepancy']])
        ->and($report->walletDiscrepancyCount)->toBe(1)
        ->and(collect($report->invariants)->firstWhere('invariant', 'all_balances_sum_to_zero'))->toMatchArray(['actual' => 5000, 'status' => 'discrepancy'])
        ->and($report->toArray()['status'])->toBe('discrepancies_found')
        ->and(DB::table('ledger_accounts')->where('wallet_id', $source->id)->value('balance'))->toBe(75000);
});

it('limits the wallet list to one wallet when asked', function () {
    ['source' => $source, 'destination' => $destination] = consistentLedger();
    DB::table('ledger_accounts')->whereIn('wallet_id', [$source->id, $destination->id])->increment('balance', 1);

    $report = reconcile(walletId: $destination->id);

    expect(collect($report->wallets)->pluck('walletId')->all())->toBe([$destination->id])
        ->and($report->walletDiscrepancyCount)->toBe(1)
        ->and($report->totals['walletsChecked'])->toBe(1);
});

it('reports a transaction whose entries do not balance', function () {
    consistentLedger();
    $bystander = Wallet::factory()->create();
    $transfer = Transaction::query()->where('type', 'transfer')->sole();
    // The deferred balance trigger only fires at COMMIT, which the test transaction never reaches.
    DB::table('ledger_entries')->insert([
        'transaction_id' => $transfer->id, 'ledger_account_id' => $bystander->ledgerAccount->id,
        'direction' => 'credit', 'amount' => 100, 'balance_after' => 100, 'created_at' => now(),
    ]);

    $unbalanced = issue(reconcile(), 'unbalanced_entries');

    expect($unbalanced['count'])->toBe(1)
        ->and($unbalanced['examples'][0]['transactionId'])->toBe($transfer->id)
        ->and($unbalanced['examples'][0]['detail'])->toBe('3 entries (1 debit, 2 credit) on 3 accounts; debits 30000, credits 30100, amount 30000');
});

it('reports a balance_after that breaks the running balance', function () {
    $wallet = Wallet::factory()->withBalance(10000)->create();
    $openingAccount = LedgerAccount::findSystemAccount(SystemAccount::OpeningBalance);
    $transactionId = (string) Str::uuid7();
    // Balanced, and the stored balances agree with the entries; only the wallet entry's balance_after is wrong.
    DB::table('transactions')->insert(['id' => $transactionId, 'type' => 'opening_balance', 'amount' => 500, 'created_at' => now()]);
    DB::table('ledger_entries')->insert([
        ['transaction_id' => $transactionId, 'ledger_account_id' => $openingAccount->id, 'direction' => 'debit', 'amount' => 500, 'balance_after' => $openingAccount->balance - 500, 'created_at' => now()],
        ['transaction_id' => $transactionId, 'ledger_account_id' => $wallet->ledgerAccount->id, 'direction' => 'credit', 'amount' => 500, 'balance_after' => 99999, 'created_at' => now()],
    ]);
    DB::table('ledger_accounts')->where('id', $openingAccount->id)->decrement('balance', 500);
    DB::table('ledger_accounts')->where('id', $wallet->ledgerAccount->id)->increment('balance', 500);

    $report = reconcile();
    $broken = issue($report, 'running_balance_broken');

    expect($broken['count'])->toBe(1)
        ->and($broken['examples'][0])->toMatchArray(['transactionId' => $transactionId, 'walletId' => $wallet->id])
        ->and($broken['examples'][0]['detail'])->toEndWith('balance_after 99999, running sum 10500')
        ->and($report->walletDiscrepancyCount)->toBe(0);
});

it('reports an opening balance that did not come from the opening balance account', function () {
    $wallet = Wallet::factory()->create();
    $transaction = postBareTransaction(TransactionType::OpeningBalance, 5000, LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing)->id, $wallet->ledgerAccount->id);

    expect(issue(reconcile(), 'opening_balance_wrong_accounts')['examples'])->toBe([[
        'transactionId' => $transaction->id, 'walletId' => $wallet->id, 'detail' => 'debited paymentx_clearing, credited customer_wallet',
    ]]);
});

it('reports a deposit in the ledger with no deposit record', function () {
    $wallet = Wallet::factory()->create();
    $transaction = postBareTransaction(TransactionType::Deposit, 5000, LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing)->id, $wallet->ledgerAccount->id);

    $report = reconcile();

    expect(issue($report, 'deposit_record_missing')['examples'])->toBe([[
        'transactionId' => $transaction->id, 'walletId' => $wallet->id, 'detail' => 'no deposits record for this ledger transaction',
    ]])
        ->and(collect($report->invariants)->firstWhere('invariant', 'paymentx_clearing_equals_minus_deposits'))
        ->toMatchArray(['expected' => 0, 'actual' => -5000, 'status' => 'discrepancy']);
});

it('reports a deposit record that disagrees with its ledger entries', function () {
    $credited = Wallet::factory()->create();
    $recorded = Wallet::factory()->create();
    $transaction = postBareTransaction(TransactionType::Deposit, 5000, LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing)->id, $credited->ledgerAccount->id);
    DB::table('deposits')->insert([
        'transaction_id' => $transaction->id, 'provider' => 'paymentx', 'provider_reference' => 'DEP-1',
        'wallet_id' => $recorded->id, 'amount' => 6000, 'currency' => 'NGN', 'created_at' => now(),
    ]);

    $mismatch = issue(reconcile(), 'deposit_record_mismatch');

    expect($mismatch['examples'][0]['detail'])->toBe("credited {$credited->id} instead of wallet {$recorded->id}; deposit record says 6000, ledger moved 5000")
        ->and(issue(reconcile(), 'deposit_without_processed_event')['count'])->toBe(1);
});

it('reports a deposit that differs from what PaymentX sent', function (array $sentDetails, string $detail) {
    ['destination' => $credited] = consistentLedger();
    // The deposit and the ledger agree with each other, so only PaymentX's own message shows the mistake.
    DB::table('webhook_events')->where('event_id', 'evt-1')->update(['payload' => json_encode(['data' => [
        'reference' => 'DEP-1', 'walletId' => $credited->id, 'amount' => 25000, 'currency' => 'NGN', ...$sentDetails,
    ]])]);

    $report = reconcile();

    expect(issue($report, 'deposit_event_mismatch')['examples'])->toHaveCount(1)
        ->and(issue($report, 'deposit_event_mismatch')['examples'][0]['walletId'])->toBe($credited->id)
        ->and(issue($report, 'deposit_event_mismatch')['examples'][0]['detail'])->toBe(str_replace('{credited}', $credited->id, $detail))
        ->and($report->discrepancyCount())->toBe(1);
})->with([
    'another amount' => [['amount' => 26000], 'PaymentX sent amount 26000, we recorded 25000'],
    'another wallet' => [['walletId' => '019b4b8e-0000-7000-8000-000000000000'], 'PaymentX sent wallet 019b4b8e-0000-7000-8000-000000000000, we recorded {credited}'],
    'another reference' => [['reference' => 'DEP-2'], 'PaymentX sent reference DEP-2, we recorded DEP-1'],
    'another currency' => [['currency' => 'USD'], 'PaymentX sent currency USD, we recorded NGN'],
    'no amount' => [['amount' => null], 'PaymentX sent amount nothing, we recorded 25000'],
]);

it('accepts a deposit whose wallet ID PaymentX sent in capitals', function () {
    $wallet = Wallet::factory()->create();
    app(ReceivePaymentXEvent::class)->handle([
        'eventId' => 'evt-1',
        'eventType' => 'deposit.success',
        'data' => ['reference' => 'DEP-1', 'walletId' => Str::upper($wallet->id), 'amount' => 25000, 'currency' => 'NGN', 'status' => 'successful'],
    ]);

    expect(DB::table('deposits')->count())->toBe(1)
        ->and(reconcile()->isConsistent())->toBeTrue();
});

it('reports a PaymentX event left unprocessed, but not one that has just arrived', function () {
    $this->freezeTime();
    foreach (['evt-stuck' => 11, 'evt-recent' => 9] as $eventId => $minutesAgo) {
        DB::table('webhook_events')->insert([
            'id' => (string) Str::uuid7(), 'provider' => 'paymentx', 'event_id' => $eventId, 'event_type' => 'deposit.success',
            'payload' => '{}', 'payload_hash' => str_repeat('0', 64), 'status' => 'received', 'received_at' => now()->subMinutes($minutesAgo), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $unprocessed = issue(reconcile(), 'event_never_processed');

    expect($unprocessed['count'])->toBe(1)
        ->and($unprocessed['examples'][0]['detail'])->toBe('event evt-stuck (deposit.success) has waited since '.now()->subMinutes(11)->utc()->format('Y-m-d\TH:i:s\Z'));
});

it('reports a transfer in the ledger with no transfer record', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();
    $transaction = postBareTransaction(TransactionType::Transfer, 4000, $source->ledgerAccount->id, $destination->ledgerAccount->id);

    expect(issue(reconcile(), 'transfer_record_missing')['examples'])->toBe([[
        'transactionId' => $transaction->id, 'walletId' => $source->id, 'detail' => 'no transfers record for this ledger transaction',
    ]]);
});

it('reports a transfer record that disagrees with where the money went and how much moved', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $intended = Wallet::factory()->create();
    $actual = Wallet::factory()->create();
    $transaction = postBareTransaction(TransactionType::Transfer, 4000, $source->ledgerAccount->id, $actual->ledgerAccount->id);
    DB::table('transfers')->insert([
        'transaction_id' => $transaction->id, 'source_wallet_id' => $source->id, 'destination_wallet_id' => $intended->id,
        'reference' => 'TRF-1', 'request_hash' => hash('sha256', "{$intended->id}|9999|NGN"), 'created_at' => now(),
    ]);

    expect(issue(reconcile(), 'transfer_record_mismatch')['examples'][0]['detail'])->toBe(
        "credited {$actual->id} instead of destination wallet {$intended->id}; the transfer request was for a different amount than the ledger moved (4000)"
    );
});

it('reports transfer and deposit records attached to the wrong kind of transaction', function () {
    $wallet = Wallet::factory()->withBalance(10000)->create();
    $other = Wallet::factory()->create();
    $opening = Transaction::query()->where('type', 'opening_balance')->sole();
    DB::table('transfers')->insert([
        'transaction_id' => $opening->id, 'source_wallet_id' => $other->id, 'destination_wallet_id' => $wallet->id,
        'reference' => 'TRF-1', 'request_hash' => hash('sha256', "{$wallet->id}|10000|NGN"), 'created_at' => now(),
    ]);

    expect(issue(reconcile(), 'record_on_wrong_transaction_type')['examples'][0]['detail'])->toBe('transfer record on a opening_balance transaction');
});

it('reports a processed PaymentX event that credited nothing and a wallet with no ledger account', function () {
    $walletId = (string) Str::uuid7();
    DB::table('wallets')->insert(['id' => $walletId, 'customer_id' => Wallet::factory()->create()->customer_id, 'currency' => 'NGN', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('webhook_events')->insert([
        'id' => (string) Str::uuid7(), 'provider' => 'paymentx', 'event_id' => 'evt-ghost', 'event_type' => 'deposit.success',
        'payload' => '{}', 'payload_hash' => str_repeat('0', 64), 'status' => 'processed', 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $report = reconcile();

    expect(issue($report, 'processed_event_without_deposit')['examples'][0]['detail'])->toBe('event evt-ghost is processed but references no deposit')
        ->and(issue($report, 'wallet_without_ledger_account')['examples'][0]['walletId'])->toBe($walletId);
});

it('caps the listed examples but counts every problem', function () {
    $wallets = Wallet::factory()->count(3)->create();
    $wallets->each(fn (Wallet $wallet) => postBareTransaction(TransactionType::Deposit, 100, LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing)->id, $wallet->ledgerAccount->id));

    $missing = issue(reconcile(limit: 2), 'deposit_record_missing');

    expect($missing['count'])->toBe(3)
        ->and($missing['examples'])->toHaveCount(2);
});

it('leaves the connection writable afterwards', function () {
    reconcile();

    expect(fn () => Wallet::factory()->create())->not->toThrow(Throwable::class);
});
