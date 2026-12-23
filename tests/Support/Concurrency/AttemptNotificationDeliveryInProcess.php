<?php

namespace Tests\Support\Concurrency;

use App\Modules\Notifications\Actions\AttemptNotificationDelivery;
use App\Modules\Notifications\Delivery\NotificationProvider;

/**
 * Runs one delivery attempt inside a separate PHP process, starting at a
 * shared instant so attempts reach PostgreSQL at the same moment.
 *
 * With $crashWhen set, the process really dies (exit) at that point, so
 * the database sees exactly what a killed worker leaves behind:
 *   before-send  claimed, but the provider never heard about it
 *   after-send   the provider accepted it, but the outcome was never recorded
 */
final readonly class AttemptNotificationDeliveryInProcess
{
    /**
     * @param  'before-send'|'after-send'|null  $crashWhen
     */
    public function __construct(
        private string $notificationId,
        private float $startAt,
        private ?string $crashWhen = null,
    ) {}

    public function __invoke(): string
    {
        if ($this->crashWhen !== null) {
            app()->instance(NotificationProvider::class, new CrashingNotificationProvider($this->crashWhen));
        }

        $attemptNotificationDelivery = app(AttemptNotificationDelivery::class);

        usleep(max(0, (int) (($this->startAt - microtime(true)) * 1_000_000)));

        return $attemptNotificationDelivery->handle($this->notificationId);
    }
}
