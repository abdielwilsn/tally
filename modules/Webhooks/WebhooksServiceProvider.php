<?php

namespace Modules\Webhooks;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Webhooks\Console\ReprocessStuckPaymentXEvents;
use Modules\Webhooks\Console\SignPaymentXWebhook;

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
            // A killed scheduler leaves its lock behind, so expire it before the next run instead of
            // after Laravel's 24 hours. Overlapping runs are safe: each event is decided under a row lock.
            $schedule->command(ReprocessStuckPaymentXEvents::class)
                ->everyFiveMinutes()
                ->withoutOverlapping(expiresAt: 4);
        });
    }
}
