<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Notifications\Delivery\NotificationProvider;
use App\Modules\Notifications\Enums\NotificationStatus;
use App\Modules\Notifications\Models\Notification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AttemptNotificationDelivery
{
    public function __construct(private NotificationProvider $provider) {}

    /**
     * Make one delivery attempt, if this worker wins the notification.
     *
     * Safe to call any number of times, from any number of workers:
     *   1. Claim: one atomic UPDATE takes the next attempt number and pushes
     *      next_attempt_at forward by the lease. Only one caller can match
     *      the row; the rest find it not due and return "skipped".
     *   2. Send, outside any database transaction, so no lock is held while
     *      waiting on the network. The notification ID goes as the
     *      idempotency key.
     *   3. Record the result, but only if the row still carries this
     *      attempt number. A worker that outlived its lease cannot overwrite
     *      the attempt that replaced it.
     *
     * If the worker dies anywhere in between, the lease expires, the row is
     * due again and the sweeper re-queues it. Nothing here touches money.
     *
     * @return 'delivered'|'retrying'|'failed'|'skipped'
     */
    public function handle(string $notificationId): string
    {
        $attempt = $this->claim($notificationId);

        if ($attempt === null) {
            return 'skipped';
        }

        $notification = Notification::query()->findOrFail($notificationId);

        try {
            $this->provider->send($notification->id, $notification->payload());
        } catch (Throwable $exception) {
            return $this->recordFailure($notification, $attempt, $exception);
        }

        $this->recordOutcome($notification->id, $attempt, [
            'status' => NotificationStatus::Delivered,
            'delivered_at' => now(),
            'next_attempt_at' => null,
        ]);

        Log::info('Delivered a notification.', ['notification_id' => $notification->id, 'attempt' => $attempt]);

        return 'delivered';
    }

    /**
     * @return int|null the attempt number now owned by this worker, or null if another worker owns it or it is not due
     */
    private function claim(string $notificationId): ?int
    {
        $now = now();

        $claimed = DB::selectOne(<<<'SQL'
            UPDATE notifications
            SET attempts = attempts + 1, next_attempt_at = ?, updated_at = ?
            WHERE id = ? AND status = ? AND next_attempt_at <= ?
            RETURNING attempts
            SQL, [
            $now->addSeconds(config()->integer('notifications.lease_seconds')),
            $now,
            $notificationId,
            NotificationStatus::Pending->value,
            $now,
        ]);

        return $claimed === null ? null : (int) $claimed->attempts;
    }

    /**
     * @return 'retrying'|'failed'
     */
    private function recordFailure(Notification $notification, int $attempt, Throwable $exception): string
    {
        $error = Str::limit($exception::class.': '.$exception->getMessage(), 1000);
        $context = ['notification_id' => $notification->id, 'attempt' => $attempt, 'error' => $error];

        if ($attempt >= config()->integer('notifications.max_attempts')) {
            $this->recordOutcome($notification->id, $attempt, [
                'status' => NotificationStatus::Failed,
                'last_error' => $error,
                'failed_at' => now(),
                'next_attempt_at' => null,
            ]);

            Log::error('A notification exhausted its delivery attempts.', $context);

            return 'failed';
        }

        $retryAt = $this->retryAt($attempt);

        $this->recordOutcome($notification->id, $attempt, [
            'last_error' => $error,
            'next_attempt_at' => $retryAt,
        ]);

        Log::warning('A notification delivery attempt failed; it will be retried.', [...$context, 'retry_at' => $retryAt->toIso8601String()]);

        return 'retrying';
    }

    private function retryAt(int $failedAttempt): CarbonImmutable
    {
        /** @var list<int> $backoff */
        $backoff = config()->array('notifications.backoff_seconds');

        return now()->addSeconds($backoff[min($failedAttempt, count($backoff)) - 1] ?? 60);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recordOutcome(string $notificationId, int $attempt, array $attributes): void
    {
        Notification::query()
            ->whereKey($notificationId)
            ->where('status', NotificationStatus::Pending)
            ->where('attempts', $attempt)
            ->update($attributes);
    }
}
