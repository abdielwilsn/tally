<?php

use App\Modules\Reconciliation\Actions\GenerateReconciliationReport;
use Database\Seeders\ReconciliationDiscrepancySeeder;
use Illuminate\Support\Facades\DB;

it('introduces three discrepancies that reconciliation detects', function () {
    $this->seed(ReconciliationDiscrepancySeeder::class);

    $report = app(GenerateReconciliationReport::class)->handle();
    $issues = collect($report->issues)->pluck('count', 'check')->all();

    expect($report->wallets)->toHaveCount(1)
        ->and($report->wallets[0])->toMatchArray(['recordedBalance' => 50000, 'expectedBalance' => 45000, 'difference' => 5000, 'status' => 'discrepancy'])
        ->and($issues)->toBe(['running_balance_broken' => 1, 'deposit_record_missing' => 1])
        ->and(collect($report->invariants)->where('status', 'discrepancy')->pluck('invariant')->all())
        ->toBe(['all_balances_sum_to_zero', 'paymentx_clearing_equals_minus_deposits']);
});

it('refuses to run in production', function () {
    $this->app['env'] = 'production';

    // Invoked directly: in production `db:seed` already stops at its own confirmation prompt.
    $seeder = app(ReconciliationDiscrepancySeeder::class)->setContainer(app());

    expect(fn () => $seeder->__invoke())->toThrow(RuntimeException::class, 'Refusing to corrupt financial records in production.');
    expect(DB::table('customers')->count())->toBe(0);
});
