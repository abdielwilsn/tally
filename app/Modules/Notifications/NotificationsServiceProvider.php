<?php

namespace App\Modules\Notifications;

use App\Modules\Notifications\Console\DispatchDueNotifications;
use App\Modules\Notifications\Console\RetryFailedNotifications;
use App\Modules\Notifications\Console\SwitchSimulatedProvider;
use App\Modules\Notifications\Delivery\NotificationProvider;
use App\Modules\Notifications\Delivery\SimulatedNotificationProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class NotificationsServiceProvider extends ServiceProvider
{
    /**
     * Bind the notification provider. The simulated one is the only
     * implementation; a real provider would be bound here instead.
     */
    public function register(): void
    {
        $this->app->bind(NotificationProvider::class, SimulatedNotificationProvider::class);
    }

    /**
     * Register the module's console commands and the outbox sweeper.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DispatchDueNotifications::class, RetryFailedNotifications::class, SwitchSimulatedProvider::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(DispatchDueNotifications::class)
                ->everyMinute()
                ->withoutOverlapping();
        });
    }
}
