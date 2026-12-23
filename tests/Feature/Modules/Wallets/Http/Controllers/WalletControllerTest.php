<?php

use App\Modules\Customers\Models\Customer;
use App\Modules\Ledger\Actions\OpenWalletAccount;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;

describe('store', function () {
    it('creates a zero-balance NGN wallet for an existing customer', function () {
        $customer = Customer::factory()->create();

        $response = $this->postJson('/wallets', ['customerId' => $customer->id]);

        $response->assertCreated()
            ->assertJsonPath('data.customerId', $customer->id)
            ->assertJsonPath('data.currency', 'NGN')
            ->assertJsonPath('data.balance', 0);
        $walletId = $response->json('data.id');
        expect($walletId)->toBeUuid();
        $this->assertDatabaseHas('wallets', ['id' => $walletId, 'customer_id' => $customer->id, 'currency' => 'NGN']);
        $this->assertDatabaseHas('ledger_accounts', ['wallet_id' => $walletId, 'kind' => 'customer_wallet', 'balance' => 0]);
    });

    it('lets a customer own several wallets', function () {
        $customer = Customer::factory()->create();

        $this->postJson('/wallets', ['customerId' => $customer->id])->assertCreated();
        $this->postJson('/wallets', ['customerId' => $customer->id])->assertCreated();

        expect(Wallet::query()->where('customer_id', $customer->id)->count())->toBe(2);
    });

    it('returns 422 when the customer is missing, malformed or does not exist', function (array $payload, string $message) {
        $response = $this->postJson('/wallets', $payload);

        $response->assertUnprocessable()->assertJsonValidationErrors(['customerId' => $message]);
        $this->assertDatabaseCount('wallets', 0);
    })->with([
        'missing' => [[], 'The customer id field is required.'],
        'not a uuid' => [['customerId' => 'customer-001'], 'The customer id field must be a valid UUID.'],
        'unknown customer' => [['customerId' => '019b4b8e-0000-7000-8000-000000000000'], 'The selected customer id is invalid.'],
    ]);

    it('leaves no wallet behind when its ledger account cannot be opened', function () {
        $customer = Customer::factory()->create();
        $this->app->instance(OpenWalletAccount::class, new class extends OpenWalletAccount
        {
            public function handle(string $walletId): LedgerAccount
            {
                throw new RuntimeException('Simulated failure while opening the ledger account.');
            }
        });

        $response = $this->postJson('/wallets', ['customerId' => $customer->id]);

        $response->assertInternalServerError();
        $this->assertDatabaseCount('wallets', 0);
        $this->assertDatabaseMissing('ledger_accounts', ['kind' => 'customer_wallet']);
    });
});

describe('show', function () {
    it('returns the wallet with the balance held on its ledger account', function () {
        $wallet = Wallet::factory()->create();
        DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->update(['balance' => 5000]);

        $response = $this->getJson("/wallets/{$wallet->id}");

        $response->assertOk()->assertExactJson(['data' => [
            'id' => $wallet->id,
            'customerId' => $wallet->customer_id,
            'currency' => 'NGN',
            'balance' => 5000,
            'createdAt' => $wallet->created_at->toIso8601ZuluString(),
        ]]);
    });

    it('returns 404 without internal details for an unknown or malformed wallet id', function (string $walletId) {
        $response = $this->getJson("/wallets/{$walletId}");

        $response->assertNotFound()->assertExactJson(['message' => 'Resource not found.', 'code' => 'not_found']);
    })->with([
        'unknown uuid' => '019b4b8e-0000-7000-8000-000000000000',
        'not a uuid' => 'wallet-001',
    ]);
});
