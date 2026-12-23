<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Notifications\Enums\NotificationStatus;
use App\Modules\Notifications\Models\Notification;

class ResetFailedNotifications
{
    /**
     * Return failed notifications to pending with a fresh set of attempts.
     *
     * They become due immediately, so the sweeper queues them on its next
     * run. Notifications that have not failed are never touched.
     *
     * @param  string|null  $notificationId  reset only this one; null resets every failed notification
     * @return int how many were reset
     */
    public function handle(?string $notificationId = null): int
    {
        return Notification::query()
            ->where('status', NotificationStatus::Failed)
            ->when($notificationId !== null, fn ($query) => $query->whereKey($notificationId))
            ->update([
                'status' => NotificationStatus::Pending,
                'attempts' => 0,
                'failed_at' => null,
                'next_attempt_at' => now(),
            ]);
    }
}
