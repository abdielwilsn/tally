<?php

use App\Modules\Wallets\Models\Wallet;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

it('succeeds and says so when everything reconciles', function () {
    Wallet::factory()->withBalance(10000)->create();

    $this->artisan('ledger:reconcile')->expectsOutput('Consistent: no discrepancies found.')->assertSuccessful();
});

it('prints the report as JSON in the documented shape and fails on a discrepancy', function () {
    Log::spy();
    $wallet = Wallet::factory()->withBalance(45000)->create();
    DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->increment('balance', 5000);

    $exitCode = Artisan::call('ledger:reconcile', ['--format' => 'json']);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(1)
        ->and($report['status'])->toBe('discrepancies_found')
        ->and($report['summary']['discrepancies'])->toBe(2)
        ->and($report['wallets'])->toBe([[
            'walletId' => $wallet->id, 'recordedBalance' => 50000, 'expectedBalance' => 45000, 'difference' => 5000, 'status' => 'discrepancy',
        ]]);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['wallet_discrepancies'] === 1);
});

it('also writes the JSON report to a file', function () {
    Wallet::factory()->withBalance(10000)->create();
    $path = tempnam(sys_get_temp_dir(), 'reconciliation');

    $this->artisan('ledger:reconcile', ['--output' => $path])->assertSuccessful();

    expect(json_decode((string) file_get_contents($path), true)['status'])->toBe('consistent');
    unlink($path);
});

it('rejects an unknown format or a malformed wallet ID', function (array $options, string $message) {
    $this->artisan('ledger:reconcile', $options)->expectsOutput($message)->assertFailed();
})->with([
    'format' => [['--format' => 'xml'], 'The format must be table or json.'],
    'wallet' => [['--wallet' => 'not-a-uuid'], 'The wallet must be a wallet ID (UUID).'],
]);

it('runs every day at 02:00 without overlapping runs', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'ledger:reconcile'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 2 * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
