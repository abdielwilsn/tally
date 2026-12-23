<?php

namespace App\Modules\Reconciliation;

use App\Modules\Reconciliation\Console\ReconcileLedger;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class ReconciliationServiceProvider extends ServiceProvider
{
    /**
     * Register the reconciliation command and its daily run.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ReconcileLedger::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(ReconcileLedger::class)
                ->dailyAt('02:00')
                ->withoutOverlapping();
        });
    }
}
