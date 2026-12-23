<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Notifications\Enums\NotificationStatus;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Models\Notification;
use Illuminate\Contracts\Bus\Dispatcher;

class QueueDueNotifications
{
    public function __construct(private Dispatcher $jobDispatcher) {}

    /**
     * Queue delivery for pending notifications that are due, longest overdue first.
     *
     * Queueing a notification that already has a job waiting is harmless:
     * only one job can claim it.
     *
     * @return int how many were queued
     */
    public function handle(int $limit): int
    {
        $dueNotificationIds = Notification::query()
            ->where('status', NotificationStatus::Pending)
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit($limit)
            ->pluck('id');

        foreach ($dueNotificationIds as $notificationId) {
            $this->jobDispatcher->dispatch(new DeliverNotification($notificationId));
        }

        return $dueNotificationIds->count();
    }
}
