<?php

use App\Modules\Deposits\PaymentX\PaymentXSignature;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

it('accepts a body signed with the shared secret', function () {
    $wallet = Wallet::factory()->create();

    $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id))->assertOk();
});

it('accepts the signature in upper-case hex', function () {
    $wallet = Wallet::factory()->create();
    $body = json_encode($this->paymentXEvent($wallet->id));

    $this->sendPaymentXWebhook($body, strtoupper(PaymentXSignature::sign($body, 'test-paymentx-secret')))->assertOk();
});

it('returns 401 and records nothing for a missing or invalid signature', function (string $signature) {
    $wallet = Wallet::factory()->create();
    Log::spy();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id), $signature);

    $response->assertUnauthorized()->assertExactJson([
        'message' => 'The webhook signature is missing or invalid.',
        'code' => 'invalid_signature',
    ]);
    expect(DB::table('webhook_events')->count())->toBe(0)
        ->and(DB::table('deposits')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => ! array_key_exists('body', $context));
})->with([
    'missing' => '',
    'garbage' => 'not-a-signature',
    'signed with another secret' => hash_hmac('sha256', 'anything', 'wrong-secret'),
]);

it('returns 401 when the body was altered after signing', function () {
    $wallet = Wallet::factory()->create();
    $signedBody = json_encode($this->paymentXEvent($wallet->id, ['amount' => 25000]));
    $tamperedBody = str_replace('25000', '2500000', $signedBody);

    $response = $this->sendPaymentXWebhook($tamperedBody, PaymentXSignature::sign($signedBody, 'test-paymentx-secret'));

    $response->assertUnauthorized();
    expect(DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance'))->toBe(0);
});

it('returns 413 for a body larger than the configured limit', function () {
    config(['services.paymentx.webhook_max_bytes' => 100]);

    $this->sendPaymentXWebhook(str_repeat('a', 101))->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
});

it('refuses every webhook with 503 when no secret is configured', function () {
    config(['services.paymentx.webhook_secret' => null]);
    $wallet = Wallet::factory()->create();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id));

    $response->assertServiceUnavailable()->assertJsonPath('code', 'webhook_not_configured');
    expect(DB::table('webhook_events')->count())->toBe(0);
});
