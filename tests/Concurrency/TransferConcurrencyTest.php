<?php

use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Modules\Transfers\Models\Transfer;
use Modules\Wallets\Models\Wallet;
use Tests\Support\Concurrency\AttemptTransfer;

/*
| Each AttemptTransfer runs in its own PHP process with its own PostgreSQL
| connection, and all of them start at the same instant. These tests exercise
| real row locks and transactions, not mocks.
*/

/**
 * @param  list<array{0: Wallet, 1: Wallet, 2: int, 3: string}>  $transfers  [source, destination, amount, reference]
 * @return list<array{outcome: string, transferId: string|null, error: string|null}>
 */
function runSimultaneously(array $transfers): array
{
    $startAt = microtime(true) + 2.0;

    $tasks = array_map(
        fn (array $transfer): Closure => (new AttemptTransfer($transfer[0]->id, $transfer[1]->id, $transfer[2], $transfer[3], $startAt))(...),
        $transfers,
    );

    return array_values(Concurrency::driver('process')->run($tasks));
}

function committedBalance(Wallet $wallet): int
{
    return (int) DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance');
}

/**
 * Replays every entry on every account in order and checks that each running
 * balance follows from the previous one and ends at the stored balance.
 */
function expectRunningBalancesToBeConsistent(): void
{
    $entries = DB::table('ledger_entries')->orderBy('id')->get()->groupBy('ledger_account_id');

    foreach ($entries as $accountId => $accountEntries) {
        $balance = 0;

        foreach ($accountEntries as $entry) {
            $balance += $entry->direction === 'credit' ? $entry->amount : -$entry->amount;
            expect($entry->balance_after)->toBe($balance, "Running balance broken on account {$accountId}, entry {$entry->id}");
        }

        expect((int) DB::table('ledger_accounts')->where('id', $accountId)->value('balance'))->toBe($balance);
    }
}

it('lets only one of two simultaneous 7,000 transfers from a 10,000 wallet succeed', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $firstDestination = Wallet::factory()->create();
    $secondDestination = Wallet::factory()->create();

    $results = runSimultaneously([
        [$source, $firstDestination, 7000, 'TRF-A'],
        [$source, $secondDestination, 7000, 'TRF-B'],
    ]);

    expect(collect($results)->pluck('outcome')->sort()->values()->all())->toBe(['created', 'insufficient_funds'], json_encode($results));
    expect(committedBalance($source))->toBe(3000)
        ->and(committedBalance($firstDestination) + committedBalance($secondDestination))->toBe(7000)
        ->and(Transfer::query()->count())->toBe(1);
    expectRunningBalancesToBeConsistent();
});

it('creates exactly one transfer for concurrent identical requests', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();

    // After one transfer the wallet cannot afford another, so a repeat must be recognised before funds are checked.
    $results = runSimultaneously(array_fill(0, 5, [$source, $destination, 7000, 'TRF-SAME']));

    $outcomes = collect($results)->countBy('outcome')->sortKeys()->all();
    expect($outcomes)->toBe(['created' => 1, 'replayed' => 4], json_encode($results));
    expect(collect($results)->pluck('transferId')->unique()->count())->toBe(1);
    expect(committedBalance($source))->toBe(3000)
        ->and(committedBalance($destination))->toBe(7000)
        ->and(Transfer::query()->count())->toBe(1);
});

it('creates one transfer and refuses the rest when conflicting details for a reference arrive concurrently', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $firstDestination = Wallet::factory()->create();
    $secondDestination = Wallet::factory()->create();

    $results = runSimultaneously([
        [$source, $firstDestination, 6000, 'TRF-SAME'],
        [$source, $secondDestination, 6000, 'TRF-SAME'],
        [$source, $firstDestination, 7000, 'TRF-SAME'],
        [$source, $secondDestination, 7000, 'TRF-SAME'],
        [$source, $firstDestination, 8000, 'TRF-SAME'],
        [$source, $secondDestination, 8000, 'TRF-SAME'],
    ]);

    expect(collect($results)->countBy('outcome')->sortKeys()->all())->toBe(['conflict' => 5, 'created' => 1], json_encode($results));
    $createdTransfer = Transfer::query()->with('transaction')->sole();
    expect(collect($results)->firstWhere('outcome', 'created')['transferId'])->toBe($createdTransfer->transaction_id);
    expect(committedBalance($source))->toBe(10000 - $createdTransfer->transaction->amount)
        ->and(committedBalance($firstDestination) + committedBalance($secondDestination))->toBe($createdTransfer->transaction->amount);
    expectRunningBalancesToBeConsistent();
});

it('keeps balances consistent for simultaneous transfers in opposite directions', function () {
    $walletA = Wallet::factory()->withBalance(10000)->create();
    $walletB = Wallet::factory()->withBalance(10000)->create();

    $transfers = [];
    foreach (range(1, 6) as $index) {
        $transfers[] = [$walletA, $walletB, 1000, "A-TO-B-{$index}"];
        $transfers[] = [$walletB, $walletA, 1000, "B-TO-A-{$index}"];
    }
    $results = runSimultaneously($transfers);

    expect(collect($results)->countBy('outcome')->all())->toBe(['created' => 12], json_encode($results));
    expect(committedBalance($walletA))->toBe(10000)
        ->and(committedBalance($walletB))->toBe(10000);
    expectRunningBalancesToBeConsistent();
});

it('never overdraws a wallet drained by many simultaneous transfers', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destinations = Wallet::factory()->count(8)->create();

    $results = runSimultaneously($destinations->values()->map(
        fn (Wallet $destination, int $index): array => [$source, $destination, 1500, "DRAIN-{$index}"],
    )->all());

    expect(collect($results)->countBy('outcome')->sortKeys()->all())->toBe(['created' => 6, 'insufficient_funds' => 2], json_encode($results));
    expect(committedBalance($source))->toBe(1000)
        ->and(DB::table('ledger_accounts')->sum('balance'))->toEqual(0);
    expectRunningBalancesToBeConsistent();
});
