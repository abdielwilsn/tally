<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Actions\ResetFailedNotifications;
use Illuminate\Console\Command;

/**
 * Gives failed notifications a fresh set of attempts, typically once the
 * provider outage that failed them is over. The sweeper then delivers them.
 */
class RetryFailedNotifications extends Command
{
    protected $signature = 'notifications:retry-failed
        {id? : Retry only this notification; omit to retry every failed one}';

    protected $description = 'Return failed notifications to pending with a fresh set of attempts';

    public function handle(ResetFailedNotifications $resetFailedNotifications): int
    {
        $notificationId = $this->argument('id');

        $resetNotificationCount = $resetFailedNotifications->handle($notificationId);

        if ($resetNotificationCount === 0) {
            $this->warn(is_string($notificationId) ? "No failed notification with ID {$notificationId}." : 'No failed notifications.');

            return is_string($notificationId) ? self::FAILURE : self::SUCCESS;
        }

        $this->info("Returned {$resetNotificationCount} notification(s) to pending; the sweeper will deliver them.");

        return self::SUCCESS;
    }
}
