<?php

use Illuminate\Support\Facades\DB;
use Modules\Deposits\Models\Deposit;
use Modules\Ledger\Enums\EntryDirection;
use Modules\Ledger\Enums\SystemAccount;
use Modules\Ledger\LedgerPoster;
use Modules\Ledger\Models\LedgerAccount;
use Modules\Ledger\Models\Transaction;
use Modules\Wallets\Models\Wallet;
use Modules\Webhooks\Models\WebhookEvent;

function depositWalletBalance(Wallet $wallet): int
{
    return (int) DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance');
}

function totalCustomerBalances(): int
{
    return (int) DB::table('ledger_accounts')->where('kind', 'customer_wallet')->sum('balance');
}

it('credits the wallet for a successful deposit and records the event as processed', function () {
    $wallet = Wallet::factory()->create();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-001'));

    $response->assertOk()
        ->assertJsonPath('data.eventId', 'evt-001')
        ->assertJsonPath('data.status', 'processed')
        ->assertJsonPath('data.reason', null)
        ->assertJsonPath('data.deliveryCount', 1);
    expect(depositWalletBalance($wallet))->toBe(25000);
    $this->assertDatabaseHas('deposits', [
        'transaction_id' => $response->json('data.depositTransactionId'),
        'provider' => 'paymentx',
        'provider_reference' => 'DEP-2026-001',
        'wallet_id' => $wallet->id,
        'amount' => 25000,
    ]);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-001', 'status' => 'processed', 'deposit_transaction_id' => $response->json('data.depositTransactionId')]);
});

it('books the deposit against the PaymentX clearing account', function () {
    $wallet = Wallet::factory()->create();

    $transactionId = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id))->json('data.depositTransactionId');

    $transaction = Transaction::query()->with('entries')->findOrFail($transactionId);
    $clearing = LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing);
    expect($transaction->type->value)->toBe('deposit');
    expect($transaction->entries->sortBy('id')->map->only('ledger_account_id', 'direction', 'amount')->values()->toArray())->toBe([
        ['ledger_account_id' => $clearing->id, 'direction' => EntryDirection::Debit, 'amount' => 25000],
        ['ledger_account_id' => $wallet->ledgerAccount->id, 'direction' => EntryDirection::Credit, 'amount' => 25000],
    ]);
    expect($clearing->refresh()->balance)->toBe(-25000);
});

it('increases total customer balances by the deposit exactly once across redeliveries', function () {
    $wallet = Wallet::factory()->create();
    $event = $this->paymentXEvent($wallet->id, eventId: 'evt-001');
    $totalBefore = totalCustomerBalances();

    $first = $this->sendPaymentXWebhook($event);
    $second = $this->sendPaymentXWebhook($event);
    $third = $this->sendPaymentXWebhook($event);

    $first->assertOk()->assertJsonPath('data.status', 'processed');
    $third->assertOk()
        ->assertJsonPath('data.status', 'processed')
        ->assertJsonPath('data.depositTransactionId', $first->json('data.depositTransactionId'))
        ->assertJsonPath('data.deliveryCount', 3);
    $second->assertOk();
    expect(totalCustomerBalances() - $totalBefore)->toBe(25000)
        ->and(Deposit::query()->count())->toBe(1)
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('recognises a redelivery whose keys are reordered as the same event', function () {
    $wallet = Wallet::factory()->create();
    $event = $this->paymentXEvent($wallet->id, eventId: 'evt-001');
    $this->sendPaymentXWebhook($event)->assertOk();

    $reordered = ['data' => array_reverse($event['data'], true), 'eventType' => $event['eventType'], 'eventId' => $event['eventId']];
    $response = $this->sendPaymentXWebhook($reordered);

    $response->assertOk()->assertJsonPath('data.deliveryCount', 2);
    expect(depositWalletBalance($wallet))->toBe(25000);
});

it('does not credit again for a different event ID referencing the same deposit', function () {
    $wallet = Wallet::factory()->create();
    $first = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-001'));

    $second = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-002'));

    $second->assertOk()
        ->assertJsonPath('data.status', 'duplicate')
        ->assertJsonPath('data.depositTransactionId', $first->json('data.depositTransactionId'));
    expect(depositWalletBalance($wallet))->toBe(25000)
        ->and(Deposit::query()->count())->toBe(1);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-002', 'status' => 'duplicate']);
});

it('returns 409 and credits nothing when a processed reference arrives with conflicting details', function (string $change) {
    $wallet = Wallet::factory()->create();
    $otherWallet = Wallet::factory()->create();
    $creditedDepositId = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-001'))->assertOk()->json('data.depositTransactionId');

    $conflicting = match ($change) {
        'amount' => $this->paymentXEvent($wallet->id, ['amount' => 90000], eventId: 'evt-002'),
        'wallet' => $this->paymentXEvent($otherWallet->id, eventId: 'evt-002'),
    };
    $response = $this->sendPaymentXWebhook($conflicting);

    $response->assertConflict()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.reason', 'conflicting_deposit_details')
        ->assertJsonPath('data.depositTransactionId', $creditedDepositId);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-002', 'status' => 'rejected', 'deposit_transaction_id' => $creditedDepositId]);
    expect(depositWalletBalance($wallet))->toBe(25000)
        ->and(depositWalletBalance($otherWallet))->toBe(0)
        ->and(Deposit::query()->count())->toBe(1);
})->with(['amount', 'wallet']);

it('returns 409 and keeps the original when an event ID is reused with a different payload', function () {
    $wallet = Wallet::factory()->create();
    $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-001'))->assertOk();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, ['reference' => 'DEP-2026-999'], eventId: 'evt-001'));

    $response->assertConflict()->assertJsonPath('code', 'webhook_event_id_reused');
    expect(depositWalletBalance($wallet))->toBe(25000);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-001', 'status' => 'processed', 'delivery_count' => 1]);
});

it('acknowledges and ignores an unsupported event type', function () {
    $wallet = Wallet::factory()->create();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-001', eventType: 'deposit.reversed'));

    $response->assertOk()->assertJsonPath('data.status', 'ignored')->assertJsonPath('data.reason', 'unsupported_event_type');
    expect(depositWalletBalance($wallet))->toBe(0);
});

it('records and rejects a deposit it cannot credit with 422', function (array $data, string $reason) {
    $wallet = Wallet::factory()->create();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, $data, eventId: 'evt-001'));

    $response->assertUnprocessable()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reason', $reason);
    expect(depositWalletBalance($wallet))->toBe(0)
        ->and(Deposit::query()->count())->toBe(0)
        ->and(DB::table('transactions')->where('type', 'deposit')->count())->toBe(0);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-001', 'status' => 'rejected', 'outcome_reason' => $reason]);
})->with([
    'not successful' => [['status' => 'failed'], 'deposit_not_successful'],
    'unsupported currency' => [['currency' => 'USD'], 'unsupported_currency'],
    'nonexistent wallet' => [['walletId' => '019b4b8e-0000-7000-8000-000000000000'], 'wallet_not_found'],
    'malformed wallet id' => [['walletId' => 'wallet-001'], 'invalid_payload'],
    'zero amount' => [['amount' => 0], 'invalid_payload'],
    'negative amount' => [['amount' => -25000], 'invalid_payload'],
    'fractional amount' => [['amount' => 250.5], 'invalid_payload'],
    'amount as string' => [['amount' => '25000'], 'invalid_payload'],
    'missing reference' => [['reference' => null], 'invalid_payload'],
]);

it('rejects amounts that are only representable as raw JSON', function (string $amountJson) {
    $wallet = Wallet::factory()->create();
    $body = sprintf('{"eventId":"evt-raw","eventType":"deposit.success","data":{"reference":"DEP-RAW","walletId":"%s","amount":%s,"currency":"NGN","status":"successful"}}', $wallet->id, $amountJson);

    $response = $this->sendPaymentXWebhook($body);

    $response->assertUnprocessable()->assertJsonPath('data.reason', 'invalid_payload');
    expect(depositWalletBalance($wallet))->toBe(0);
})->with(['float with no fraction' => '25000.0', 'beyond 64 bits' => '99999999999999999999']);

it('returns 422 without recording anything for a signed body that is not an event', function (string $body) {
    $response = $this->sendPaymentXWebhook($body);

    $response->assertUnprocessable();
    expect(WebhookEvent::query()->count())->toBe(0);
})->with([
    'no event id' => '{"eventType":"deposit.success","data":{}}',
    'no data' => '{"eventId":"evt-001","eventType":"deposit.success"}',
    'not json' => 'eventId=evt-001',
    'NUL in the event type' => '{"eventId":"evt-001","eventType":"a\\u0000b","data":{"amount":1}}',
    'NUL in a value' => '{"eventId":"evt-001","eventType":"deposit.success","data":{"reference":"a\\u0000b"}}',
    'NUL in a key' => '{"eventId":"evt-001","eventType":"deposit.success","data":{"a\\u0000b":1}}',
    'NUL after an escaped backslash' => '{"eventId":"evt-001","eventType":"deposit.success","data":{"note":"\\\\\\u0000b"}}',
    'number too large for JSON' => '{"eventId":"evt-001","eventType":"deposit.success","data":{"amount":1e999}}',
]);

it('records an event whose text only looks like an escaped NUL', function () {
    $this->sendPaymentXWebhook('{"eventId":"evt-001","eventType":"other.event","data":{"note":"\\\\u0000"}}')->assertOk();

    expect(WebhookEvent::query()->sole()->payload['data'])->toBe(['note' => '\\u0000']);
});

it('rejects a deposit too large to be real instead of failing on every delivery', function () {
    $wallet = Wallet::factory()->create();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, ['amount' => 100_000_000_000_001]));

    $response->assertUnprocessable()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reason', 'invalid_payload');
    expect(depositWalletBalance($wallet))->toBe(0);
});

it('credits a deposit of exactly the largest accepted amount', function () {
    $wallet = Wallet::factory()->create();

    $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, ['amount' => 100_000_000_000_000]))->assertOk();

    expect(depositWalletBalance($wallet))->toBe(100_000_000_000_000);
});

it('leaves the event received after a crash mid-processing and credits once on redelivery', function () {
    $wallet = Wallet::factory()->create();
    $event = $this->paymentXEvent($wallet->id, eventId: 'evt-001');
    $this->app->instance(LedgerPoster::class, new class extends LedgerPoster
    {
        protected function recordEntryAndUpdateBalance(Transaction $transaction, LedgerAccount $account, EntryDirection $direction, int $amount): void
        {
            if ($direction === EntryDirection::Credit) {
                throw new RuntimeException('Simulated crash between the debit and the credit.');
            }

            parent::recordEntryAndUpdateBalance($transaction, $account, $direction, $amount);
        }
    });

    $this->sendPaymentXWebhook($event)->assertInternalServerError();

    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-001', 'status' => 'received', 'deposit_transaction_id' => null]);
    expect(depositWalletBalance($wallet))->toBe(0)
        ->and(LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing)->balance)->toBe(0)
        ->and(Deposit::query()->count())->toBe(0);

    $this->app->forgetInstance(LedgerPoster::class);
    $retry = $this->sendPaymentXWebhook($event);

    $retry->assertOk()->assertJsonPath('data.status', 'processed')->assertJsonPath('data.deliveryCount', 2);
    expect(depositWalletBalance($wallet))->toBe(25000)
        ->and(Deposit::query()->count())->toBe(1);
});
