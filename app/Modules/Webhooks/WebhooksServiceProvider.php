<?php

namespace App\Modules\Webhooks;

use App\Modules\Webhooks\Console\ReprocessStuckPaymentXEvents;
use App\Modules\Webhooks\Console\SignPaymentXWebhook;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class WebhooksServiceProvider extends ServiceProvider
{
    /**
     * Register the module's routes, console commands and scheduled tasks.
     */
    public function boot(): void
    {
        Route::middleware('api')->group(__DIR__.'/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SignPaymentXWebhook::class, ReprocessStuckPaymentXEvents::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(ReprocessStuckPaymentXEvents::class)
                ->everyFiveMinutes()
                ->withoutOverlapping();
        });
    }
}
