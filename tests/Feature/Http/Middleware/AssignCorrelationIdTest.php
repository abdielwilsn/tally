<?php

use Illuminate\Support\Facades\DB;
use Modules\Wallets\Models\Wallet;
use Tests\Support\PaymentXWebhooks;

uses(PaymentXWebhooks::class);

it('gives each request its own correlation ID', function () {
    $firstId = $this->getJson('/health')->headers->get('X-Correlation-ID');
    $secondId = $this->getJson('/health')->headers->get('X-Correlation-ID');

    expect($firstId)->toBeUuid()
        ->and($secondId)->toBeUuid()->not->toBe($firstId);
});

it('keeps a well-formed ID sent by the caller', function () {
    $this->getJson('/health', ['X-Correlation-ID' => 'gateway:req-42'])->assertHeader('X-Correlation-ID', 'gateway:req-42');
});

it('replaces an ID that is malformed or too long to store', function (string $receivedId) {
    $correlationId = $this->getJson('/health', ['X-Correlation-ID' => $receivedId])->headers->get('X-Correlation-ID');

    expect($correlationId)->toBeUuid();
})->with([
    'empty' => '',
    'line break' => "abc\nERROR forged log line",
    'spaces' => 'not an id',
    '101 characters' => str_repeat('a', 101),
]);

it('returns the ID on refused and unknown requests too', function () {
    $this->postJson('/customers', [], ['X-Correlation-ID' => 'req-422'])->assertUnprocessable()->assertHeader('X-Correlation-ID', 'req-422');
    $this->getJson('/nowhere', ['X-Correlation-ID' => 'req-404'])->assertNotFound()->assertHeader('X-Correlation-ID', 'req-404');
});

it('stores the ID on the transfer\'s ledger transaction', function () {
    $sourceWallet = Wallet::factory()->withBalance(10000)->create();
    $destinationWallet = Wallet::factory()->create();

    $transferId = $this->postJson('/transfers', [
        'sourceWalletId' => $sourceWallet->id,
        'destinationWalletId' => $destinationWallet->id,
        'amount' => 5000,
        'reference' => 'TRF-1',
    ], ['X-Correlation-ID' => 'req-transfer'])->assertCreated()->json('data.id');

    expect(DB::table('transactions')->where('id', $transferId)->value('correlation_id'))->toBe('req-transfer');
});

it('stores the same ID on a webhook event and the deposit it credited', function () {
    $wallet = Wallet::factory()->create();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-001'))->assertOk();

    $correlationId = $response->headers->get('X-Correlation-ID');
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-001', 'correlation_id' => $correlationId]);
    $this->assertDatabaseHas('transactions', ['id' => $response->json('data.depositTransactionId'), 'correlation_id' => $correlationId]);
});
