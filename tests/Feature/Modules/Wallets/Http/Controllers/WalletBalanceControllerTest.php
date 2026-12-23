<?php

use App\Modules\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;

it('returns the wallet balance in kobo', function () {
    $wallet = Wallet::factory()->create();
    DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->update(['balance' => 25000]);

    $response = $this->getJson("/wallets/{$wallet->id}/balance");

    $response->assertOk()->assertExactJson(['data' => [
        'walletId' => $wallet->id,
        'balance' => 25000,
        'currency' => 'NGN',
    ]]);
});

it('returns a zero balance for a new wallet', function () {
    $wallet = Wallet::factory()->create();

    $this->getJson("/wallets/{$wallet->id}/balance")->assertOk()->assertJsonPath('data.balance', 0);
});

it('returns 404 for an unknown wallet', function () {
    $response = $this->getJson('/wallets/019b4b8e-0000-7000-8000-000000000000/balance');

    $response->assertNotFound()->assertJsonPath('code', 'not_found');
});
