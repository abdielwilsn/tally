<?php

use Database\Seeders\DemoWalletsSeeder;
use Illuminate\Support\Facades\DB;

it('seeds funded demo wallets whose balances are backed by ledger entries', function () {
    $this->seed(DemoWalletsSeeder::class);

    expect(DB::table('customers')->count())->toBe(2)
        ->and(DB::table('wallets')->count())->toBe(3)
        ->and(DB::table('ledger_accounts')->where('kind', 'customer_wallet')->sum('balance'))->toEqual(13_000_000)
        ->and(DB::table('ledger_accounts')->where('system_code', 'opening_balance')->value('balance'))->toBe(-13_000_000)
        ->and(DB::table('transactions')->where('type', 'opening_balance')->count())->toBe(3);
});

it('skips customers that already exist when run again', function () {
    $this->seed(DemoWalletsSeeder::class);

    $this->seed(DemoWalletsSeeder::class);

    expect(DB::table('customers')->count())->toBe(2)
        ->and(DB::table('wallets')->count())->toBe(3);
});
