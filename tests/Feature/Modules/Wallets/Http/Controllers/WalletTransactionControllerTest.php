<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Ledger\Actions\RecordOpeningBalance;
use Modules\Transfers\Actions\InitiateTransfer;
use Modules\Wallets\Models\Wallet;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    // Notification delivery is covered elsewhere; keep it out of these tests.
    Bus::fake();
});

function historyTransfer(Wallet $source, Wallet $destination, int $amount, string $reference): void
{
    app(InitiateTransfer::class)->handle($source->id, $destination->id, $amount, $reference);
}

/**
 * @return TestResponse<Response>
 */
function historyOf(Wallet $wallet, array $query = []): TestResponse
{
    return test()->getJson("/wallets/{$wallet->id}/transactions?".http_build_query($query));
}

/**
 * A wallet funded with 100,000 kobo, then: 5,000 out, 2,000 in, 7,000 out.
 *
 * @return array{wallet: Wallet, other: Wallet}
 */
function walletWithHistory(): array
{
    $wallet = Wallet::factory()->withBalance(100000)->create();
    $other = Wallet::factory()->withBalance(50000)->create();

    historyTransfer($wallet, $other, 5000, 'TRF-1');
    historyTransfer($other, $wallet, 2000, 'TRF-2');
    historyTransfer($wallet, $other, 7000, 'TRF-3');

    return ['wallet' => $wallet, 'other' => $other];
}

it('lists the wallet\'s entries newest first, each with its running balance', function () {
    ['wallet' => $wallet] = walletWithHistory();

    $response = historyOf($wallet)->assertOk();

    expect($response->json('data.*.type'))->toBe(['debit', 'credit', 'debit', 'credit'])
        ->and($response->json('data.*.transactionType'))->toBe(['transfer', 'transfer', 'transfer', 'opening_balance'])
        ->and($response->json('data.*.amount'))->toBe([7000, 2000, 5000, 100000])
        ->and($response->json('data.*.balanceAfter'))->toBe([90000, 97000, 95000, 100000])
        ->and($response->json('meta'))->toBe(['nextCursor' => null, 'limit' => 20]);
});

it('describes each entry with its transaction', function () {
    $this->travelTo('2026-12-23 18:40:12');
    $wallet = Wallet::factory()->create();
    $transaction = app(RecordOpeningBalance::class)->handle($wallet->ledgerAccount->id, 25000);
    $entryId = DB::table('ledger_entries')->where('ledger_account_id', $wallet->ledgerAccount->id)->value('id');

    historyOf($wallet)->assertOk()->assertExactJson([
        'data' => [[
            'id' => (string) $entryId,
            'transactionId' => $transaction->id,
            'transactionType' => 'opening_balance',
            'type' => 'credit',
            'amount' => 25000,
            'balanceAfter' => 25000,
            'currency' => 'NGN',
            'createdAt' => '2026-12-23T18:40:12Z',
        ]],
        'meta' => ['nextCursor' => null, 'limit' => 20],
    ]);
});

it('never includes another wallet\'s side of a shared transaction', function () {
    ['wallet' => $wallet, 'other' => $other] = walletWithHistory();

    expect(historyOf($other)->json('data.*.type'))->toBe(['credit', 'debit', 'credit', 'credit'])
        ->and(historyOf($wallet)->json('data'))->toHaveCount(4);
});

it('separates outgoing and incoming entries', function (string $type, array $amounts) {
    ['wallet' => $wallet] = walletWithHistory();

    expect(historyOf($wallet, ['type' => $type])->assertOk()->json('data.*.amount'))->toBe($amounts);
})->with([
    'outgoing' => ['debit', [7000, 5000]],
    'incoming' => ['credit', [2000, 100000]],
]);

it('filters by transaction type', function () {
    ['wallet' => $wallet] = walletWithHistory();

    expect(historyOf($wallet, ['transactionType' => 'opening_balance'])->json('data.*.amount'))->toBe([100000])
        ->and(historyOf($wallet, ['transactionType' => 'deposit'])->json('data'))->toBe([]);
});

it('filters by an inclusive amount range', function () {
    ['wallet' => $wallet] = walletWithHistory();

    expect(historyOf($wallet, ['minAmount' => 5000])->json('data.*.amount'))->toBe([7000, 5000, 100000])
        ->and(historyOf($wallet, ['maxAmount' => 5000])->json('data.*.amount'))->toBe([2000, 5000])
        ->and(historyOf($wallet, ['minAmount' => 2000, 'maxAmount' => 7000, 'type' => 'debit'])->json('data.*.amount'))->toBe([7000, 5000]);
});

it('filters by an inclusive date range, where a date alone covers the whole day in UTC', function () {
    $wallet = Wallet::factory()->create();
    foreach (['2026-12-01 00:00:00', '2026-12-10 23:59:59', '2026-12-11 00:00:00', '2026-12-20 12:00:00'] as $index => $moment) {
        $this->travelTo($moment);
        app(RecordOpeningBalance::class)->handle($wallet->ledgerAccount->id, ($index + 1) * 1000);
    }

    expect(historyOf($wallet, ['from' => '2026-12-01', 'to' => '2026-12-10'])->json('data.*.amount'))->toBe([2000, 1000])
        ->and(historyOf($wallet, ['from' => '2026-12-11'])->json('data.*.amount'))->toBe([4000, 3000])
        ->and(historyOf($wallet, ['from' => '2026-12-11T01:00:00+01:00', 'to' => '2026-12-20T12:00:00Z'])->json('data.*.amount'))->toBe([4000, 3000])
        ->and(historyOf($wallet, ['to' => '2026-12-10T23:59:59.999Z'])->json('data.*.amount'))->toBe([2000, 1000]);
});

it('pages through every entry exactly once, keeping the filters', function () {
    $wallet = Wallet::factory()->withBalance(100000)->create();
    $other = Wallet::factory()->create();
    foreach (range(1, 6) as $index) {
        historyTransfer($wallet, $other, 1000, "TRF-{$index}");
    }

    $seen = [];
    $cursor = null;
    do {
        $page = historyOf($wallet, array_filter(['type' => 'debit', 'limit' => 4, 'cursor' => $cursor]))->assertOk();
        $seen[] = $page->json('data.*.id');
        $cursor = $page->json('meta.nextCursor');
    } while ($cursor !== null);

    $allDebitIds = historyOf($wallet, ['type' => 'debit'])->json('data.*.id');
    expect(array_map(count(...), $seen))->toBe([4, 2])
        ->and(array_merge(...$seen))->toBe($allDebitIds)
        ->and($allDebitIds)->toHaveCount(6);
});

it('neither repeats nor skips entries when a transaction arrives between pages', function () {
    $wallet = Wallet::factory()->withBalance(100000)->create();
    $other = Wallet::factory()->create();
    foreach (range(1, 4) as $index) {
        historyTransfer($wallet, $other, $index * 1000, "TRF-{$index}");
    }

    $firstPage = historyOf($wallet, ['limit' => 2]);
    historyTransfer($wallet, $other, 9000, 'TRF-NEW');
    $secondPage = historyOf($wallet, ['limit' => 2, 'cursor' => $firstPage->json('meta.nextCursor')]);
    $thirdPage = historyOf($wallet, ['limit' => 2, 'cursor' => $secondPage->json('meta.nextCursor')]);

    expect($firstPage->json('data.*.amount'))->toBe([4000, 3000])
        ->and($secondPage->json('data.*.amount'))->toBe([2000, 1000])
        ->and($thirdPage->json('data.*.amount'))->toBe([100000])
        ->and($thirdPage->json('meta.nextCursor'))->toBeNull();
});

it('returns 20 entries by default and allows up to 100', function () {
    $wallet = Wallet::factory()->create();
    foreach (range(1, 101) as $index) {
        app(RecordOpeningBalance::class)->handle($wallet->ledgerAccount->id, $index);
    }

    expect(historyOf($wallet)->json('data'))->toHaveCount(20)
        ->and(historyOf($wallet, ['limit' => 100])->json('data'))->toHaveCount(100);
    historyOf($wallet, ['limit' => 101])->assertUnprocessable()->assertJsonValidationErrors('limit');
});

it('rejects invalid filters', function (array $query, string $field) {
    $wallet = Wallet::factory()->create();

    historyOf($wallet, $query)->assertUnprocessable()->assertOnlyJsonValidationErrors($field);
})->with([
    'unknown type' => [['type' => 'outgoing'], 'type'],
    'unknown transaction type' => [['transactionType' => 'refund'], 'transactionType'],
    'relative date' => [['from' => 'yesterday'], 'from'],
    'date in year zero' => [['from' => '0000-01-01'], 'from'],
    'date before 1970' => [['to' => '1969-12-31'], 'to'],
    'impossible date' => [['from' => '2026-13-01'], 'from'],
    'date-time without an offset' => [['from' => '2026-12-01T10:00:00'], 'from'],
    'to before from' => [['from' => '2026-12-10', 'to' => '2026-12-09'], 'to'],
    'zero amount' => [['minAmount' => 0], 'minAmount'],
    'fractional amount' => [['minAmount' => '10.5'], 'minAmount'],
    'amount beyond 64 bits' => [['maxAmount' => '9223372036854775808'], 'maxAmount'],
    'max below min' => [['minAmount' => 5000, 'maxAmount' => 4999], 'maxAmount'],
    'zero limit' => [['limit' => 0], 'limit'],
    'garbage cursor' => [['cursor' => 'not-a-cursor'], 'cursor'],
    'cursor with a negative position' => [['cursor' => rtrim(strtr(base64_encode('{"before":-1}'), '+/', '-_'), '=')], 'cursor'],
    'array instead of a value' => [['type' => ['debit']], 'type'],
]);

it('accepts a date range of a single day', function () {
    $wallet = Wallet::factory()->create();

    historyOf($wallet, ['from' => '2026-12-10', 'to' => '2026-12-10'])->assertOk();
});

it('returns 404 for an unknown or malformed wallet ID', function () {
    $this->getJson('/wallets/0193f7a4-0000-7000-8000-000000000000/transactions')->assertNotFound()->assertJson(['code' => 'not_found']);
    $this->getJson('/wallets/not-a-uuid/transactions')->assertNotFound();
});
