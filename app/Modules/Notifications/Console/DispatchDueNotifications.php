<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Enums\NotificationStatus;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Models\Notification;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * The outbox sweeper: queues every pending notification that is due.
 *
 * Covers each way the fast path can miss a notification: queueing failed
 * after the commit, a job was lost, a worker crashed and its lease ran out,
 * or a failed attempt's backoff has passed. Queueing a row that already
 * has a job waiting is harmless; only one job can claim it.
 */
class DispatchDueNotifications extends Command
{
    protected $signature = 'notifications:dispatch-due
        {--limit=500 : Maximum notifications to queue in one run}';

    protected $description = 'Queue delivery for every pending notification that is due';

    public function handle(Dispatcher $bus): int
    {
        $dueNotificationIds = Notification::query()
            ->where('status', NotificationStatus::Pending)
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        foreach ($dueNotificationIds as $notificationId) {
            $bus->dispatch(new DeliverNotification($notificationId));
        }

        $this->info("Queued {$dueNotificationIds->count()} due notification(s).");

        return self::SUCCESS;
    }
}
