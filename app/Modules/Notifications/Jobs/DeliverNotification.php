<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Actions\AttemptNotificationDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queue wrapper for one delivery attempt.
 *
 * Carries only the notification's stable ID; the outbox row holds the rest.
 * The queue never retries it: the outbox counts attempts, applies the
 * backoff and decides when a notification has failed, and the sweeper
 * queues the next attempt. Duplicate copies of this job are harmless,
 * because only one of them can claim the row.
 */
class DeliverNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $notificationId) {}

    public function handle(AttemptNotificationDelivery $attemptNotificationDelivery): void
    {
        $attemptNotificationDelivery->handle($this->notificationId);
    }
}
