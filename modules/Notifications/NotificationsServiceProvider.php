<?php

namespace Modules\Notifications;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Notifications\Console\DispatchDueNotifications;
use Modules\Notifications\Console\RetryFailedNotifications;
use Modules\Notifications\Console\SwitchSimulatedProvider;
use Modules\Notifications\Delivery\NotificationProvider;
use Modules\Notifications\Delivery\SimulatedNotificationProvider;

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
            // A killed scheduler leaves its lock behind, so expire it after 5 minutes instead of
            // Laravel's 24 hours. Overlapping runs are safe: only one worker can claim a row.
            $schedule->command(DispatchDueNotifications::class)
                ->everyMinute()
                ->withoutOverlapping(expiresAt: 5);
        });
    }
}
