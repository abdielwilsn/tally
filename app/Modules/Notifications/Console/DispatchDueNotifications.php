<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Actions\QueueDueNotifications;
use Illuminate\Console\Command;

/**
 * The outbox sweeper: queues every pending notification that is due.
 *
 * Covers each way the fast path can miss a notification: queueing failed
 * after the commit, a job was lost, a worker crashed and its lease ran out,
 * or a failed attempt's backoff has passed.
 */
class DispatchDueNotifications extends Command
{
    protected $signature = 'notifications:dispatch-due
        {--limit=500 : Maximum notifications to queue in one run}';

    protected $description = 'Queue delivery for every pending notification that is due';

    public function handle(QueueDueNotifications $queueDueNotifications): int
    {
        $queuedNotificationCount = $queueDueNotifications->handle(limit: max(1, (int) $this->option('limit')));

        $this->info("Queued {$queuedNotificationCount} due notification(s).");

        return self::SUCCESS;
    }
}
