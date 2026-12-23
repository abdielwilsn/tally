<?php

use App\Modules\Deposits\Models\Deposit;
use App\Modules\Wallets\Models\Wallet;
use App\Modules\Webhooks\Models\WebhookEvent;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Support\Concurrency\DeliverPaymentXEvent;

/**
 * @param  list<array{eventId: string, eventType: string, data: array<string, mixed>}>  $events
 * @return list<array{status: string, depositTransactionId: string|null, error: string|null}>
 */
function deliverSimultaneously(array $events): array
{
    $startAt = microtime(true) + 2.0;

    return array_values(Concurrency::driver('process')->run(array_map(
        fn (array $event): Closure => (new DeliverPaymentXEvent($event, $startAt))(...),
        $events,
    )));
}

/**
 * @return array{eventId: string, eventType: string, data: array<string, mixed>}
 */
function depositEvent(Wallet $wallet, string $eventId): array
{
    return [
        'eventId' => $eventId,
        'eventType' => 'deposit.success',
        'data' => ['reference' => 'DEP-2026-001', 'walletId' => $wallet->id, 'amount' => 25000, 'currency' => 'NGN', 'status' => 'successful'],
    ];
}

it('credits once when the same event is delivered concurrently', function () {
    $wallet = Wallet::factory()->create();

    $results = deliverSimultaneously(array_fill(0, 5, depositEvent($wallet, 'evt-001')));

    expect(collect($results)->countBy('status')->all())->toBe(['processed' => 5], json_encode($results));
    expect(collect($results)->pluck('depositTransactionId')->unique()->count())->toBe(1);
    expect(DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance'))->toBe(25000)
        ->and(Deposit::query()->count())->toBe(1)
        ->and(WebhookEvent::query()->sole()->delivery_count)->toBe(5);
});

it('credits once when different event IDs for the same deposit arrive concurrently', function () {
    $wallet = Wallet::factory()->create();

    $results = deliverSimultaneously(array_map(
        fn (int $index): array => depositEvent($wallet, "evt-{$index}"),
        range(1, 5),
    ));

    expect(collect($results)->countBy('status')->sortKeys()->all())->toBe(['duplicate' => 4, 'processed' => 1], json_encode($results));
    expect(collect($results)->pluck('depositTransactionId')->unique()->count())->toBe(1);
    expect(DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance'))->toBe(25000)
        ->and(Deposit::query()->count())->toBe(1)
        ->and(WebhookEvent::query()->count())->toBe(5);
});
