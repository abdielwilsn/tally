<?php

use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

it('generates a consistent history with transfers, deposits and opening balances', function () {
    $this->artisan('perf:seed-history', ['--wallets' => 10, '--transactions' => 300])
        ->expectsOutput('Reconciliation: consistent, no discrepancies.')
        ->assertSuccessful();

    // The deferred "debits equal credits" trigger only fires at COMMIT, which the test
    // transaction never reaches; make it check every generated transaction now.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(DB::table('wallets')->count())->toBe(10)
        ->and(DB::table('transactions')->count())->toBe(300)
        ->and(DB::table('ledger_entries')->count())->toBe(600)
        ->and(DB::table('transactions')->where('type', 'opening_balance')->count())->toBe(10)
        ->and(DB::table('transfers')->count() + DB::table('deposits')->count())->toBe(290)
        ->and(DB::table('transfers')->count())->toBeGreaterThan(0)
        ->and(DB::table('deposits')->count())->toBeGreaterThan(0)
        ->and(DB::table('webhook_events')->where('status', 'processed')->count())->toBe(DB::table('deposits')->count());
});

it('sorts the history in the order balances changed, with no customer ever overdrawn', function () {
    $this->artisan('perf:seed-history', ['--wallets' => 10, '--transactions' => 300])->assertSuccessful();

    $accountIds = LedgerAccount::query()->where('kind', 'customer_wallet')->pluck('id');

    foreach ($accountIds as $accountId) {
        $entries = DB::table('ledger_entries')->where('ledger_account_id', $accountId)->orderBy('id')->get();
        $running = 0;

        foreach ($entries as $entry) {
            $running += $entry->direction === 'credit' ? $entry->amount : -$entry->amount;
            expect($entry->balance_after)->toBe($running)->toBeGreaterThanOrEqual(0);
        }

        expect(LedgerAccount::query()->find($accountId)->balance)->toBe($running);
    }
});

it('makes the merchant wallet the busiest one', function () {
    $this->artisan('perf:seed-history', ['--wallets' => 20, '--transactions' => 2000])->assertSuccessful();

    $entriesPerWallet = DB::table('ledger_entries')
        ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.ledger_account_id')
        ->join('customers', 'customers.id', '=', DB::raw('(SELECT customer_id FROM wallets WHERE wallets.id = ledger_accounts.wallet_id)'))
        ->groupBy('customers.name')
        ->selectRaw('customers.name, count(*) AS entries')
        ->orderByDesc('entries')
        ->pluck('entries', 'name');

    expect($entriesPerWallet->keys()->first())->toBe('Perf Merchant')
        ->and($entriesPerWallet->first())->toBeGreaterThan(2 * $entriesPerWallet->median());
});

it('generates the same transactions for the same seed', function () {
    $this->artisan('perf:seed-history', ['--wallets' => 5, '--transactions' => 50, '--seed' => 7])->assertSuccessful();
    $this->travel(1)->seconds(); // A new run tag, so the second run's customers and references don't collide.
    $this->artisan('perf:seed-history', ['--wallets' => 5, '--transactions' => 50, '--seed' => 7])->assertSuccessful();

    // References are PERF-<run>-<position>; group each run's transfers and deposits in order.
    $runs = DB::table('transactions')
        ->leftJoin('transfers', 'transfers.transaction_id', '=', 'transactions.id')
        ->leftJoin('deposits', 'deposits.transaction_id', '=', 'transactions.id')
        ->whereIn('transactions.type', ['transfer', 'deposit'])
        ->selectRaw("split_part(coalesce(transfers.reference, deposits.provider_reference), '-', 2) AS run")
        ->selectRaw("split_part(coalesce(transfers.reference, deposits.provider_reference), '-', 3)::int AS position")
        ->addSelect('transactions.type', 'transactions.amount')
        ->orderBy('position')
        ->get()
        ->groupBy('run')
        ->map(fn ($rows) => $rows->map(fn ($row): string => "{$row->type}:{$row->amount}")->all())
        ->values();

    expect($runs)->toHaveCount(2)
        ->and($runs[0])->toHaveCount(45)
        ->and($runs[1])->toBe($runs[0]);
});

it('refuses to run in production', function () {
    $this->app['env'] = 'production';

    $this->artisan('perf:seed-history', ['--wallets' => 10, '--transactions' => 300])
        ->expectsOutput('Refusing to generate synthetic financial data in production.')
        ->assertFailed();

    expect(DB::table('transactions')->count())->toBe(0);
});

it('rejects sizes that cannot give every wallet an opening balance', function (int $wallets, int $transactions) {
    $this->artisan('perf:seed-history', ['--wallets' => $wallets, '--transactions' => $transactions])->assertFailed();

    expect(DB::table('transactions')->count())->toBe(0);
})->with([
    'too few wallets' => [2, 100],
    'no transactions beyond the openings' => [10, 10],
]);
