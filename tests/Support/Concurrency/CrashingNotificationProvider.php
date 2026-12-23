<?php

namespace Tests\Support\Concurrency;

use App\Modules\Notifications\Delivery\NotificationProvider;
use App\Modules\Notifications\Delivery\SimulatedNotificationProvider;

/**
 * Kills the worker process mid-delivery, either before the simulated
 * provider hears about the notification or right after it accepts it.
 */
final readonly class CrashingNotificationProvider implements NotificationProvider
{
    /**
     * @param  'before-send'|'after-send'  $crashWhen
     */
    public function __construct(private string $crashWhen) {}

    public function send(string $notificationId, array $payload): void
    {
        if ($this->crashWhen === 'after-send') {
            app(SimulatedNotificationProvider::class)->send($notificationId, $payload);
        }

        exit(1);
    }
}
