<?php

namespace Modules\Notifications\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Ledger\Models\Transaction;
use Modules\Notifications\Delivery\NotificationProvider;
use Modules\Notifications\Enums\NotificationStatus;
use Modules\Notifications\Models\Notification;
use Throwable;

class AttemptNotificationDelivery
{
    public function __construct(private NotificationProvider $notificationProvider) {}

    /**
     * Make one delivery attempt, if this worker wins the notification.
     *
     * Safe to call any number of times, from any number of workers:
     *   1. Claim: one atomic UPDATE takes the next attempt number and pushes
     *      next_attempt_at forward by the lease. Only one caller can match
     *      the row; the rest find it not due and return "skipped". A due row
     *      with no attempts left is marked failed instead.
     *   2. Send, outside any database transaction, so no lock is held while
     *      waiting on the network. The notification ID goes as the
     *      idempotency key.
     *   3. Record the result, but only if the row still carries this
     *      attempt number. A worker that outlived its lease cannot overwrite
     *      the attempt that replaced it.
     *
     * If the worker dies anywhere in between, the lease expires, the row is
     * due again and the sweeper re-queues it. A crash uses up its attempt, so
     * a notification that keeps killing its worker still ends up failed.
     * Nothing here touches money.
     *
     * @return 'delivered'|'retrying'|'failed'|'skipped'
     */
    public function handle(string $notificationId): string
    {
        $attemptNumber = $this->claimNextAttempt($notificationId);

        if ($attemptNumber === null) {
            return $this->markFailedIfAttemptsAreExhausted($notificationId) ? 'failed' : 'skipped';
        }

        $notification = Notification::query()->findOrFail($notificationId);

        $this->restoreCorrelationId($notification);

        try {
            $this->notificationProvider->send($notification->id, $notification->toProviderPayload());
        } catch (Throwable $exception) {
            return $this->recordFailedAttempt($notification, $attemptNumber, $exception);
        }

        $this->recordOutcomeIfAttemptIsCurrent($notification->id, $attemptNumber, [
            'status' => NotificationStatus::Delivered,
            'delivered_at' => now(),
            'next_attempt_at' => null,
        ]);

        Log::info('Delivered a notification.', ['notification_id' => $notification->id, 'transaction_id' => $notification->transaction_id, 'attempt' => $attemptNumber]);

        return 'delivered';
    }

    /**
     * Log this attempt under the request that moved the money. Retries are queued
     * by the sweeper, so they do not inherit that request's correlation ID.
     */
    private function restoreCorrelationId(Notification $notification): void
    {
        Context::add('correlation_id', Transaction::query()->whereKey($notification->transaction_id)->value('correlation_id'));
    }

    /**
     * @return int|null the attempt number now owned by this worker, or null if another worker owns it, it is not due or it has no attempts left
     */
    private function claimNextAttempt(string $notificationId): ?int
    {
        $now = now();

        $claimedRow = DB::selectOne(<<<'SQL'
            UPDATE notifications
            SET attempts = attempts + 1, next_attempt_at = ?, updated_at = ?
            WHERE id = ? AND status = ? AND next_attempt_at <= ? AND attempts < ?
            RETURNING attempts
            SQL, [
            $now->addSeconds(config()->integer('notifications.lease_seconds')),
            $now,
            $notificationId,
            NotificationStatus::Pending->value,
            $now,
            config()->integer('notifications.max_attempts'),
        ]);

        return $claimedRow === null ? null : (int) $claimedRow->attempts;
    }

    /**
     * Fail a notification whose last attempt never recorded an outcome.
     *
     * recordFailedAttempt() handles a provider that refuses. This handles a
     * worker that died, once its lease has expired. The provider may still have
     * accepted that attempt, so "failed" means delivery was never confirmed.
     */
    private function markFailedIfAttemptsAreExhausted(string $notificationId): bool
    {
        $failedRowCount = Notification::query()
            ->whereKey($notificationId)
            ->where('status', NotificationStatus::Pending)
            ->where('next_attempt_at', '<=', now())
            ->where('attempts', '>=', config()->integer('notifications.max_attempts'))
            ->update([
                'status' => NotificationStatus::Failed,
                'last_error' => DB::raw("'Attempt limit reached without a confirmed delivery.' || COALESCE(' Last recorded error: ' || last_error, '')"),
                'failed_at' => now(),
                'next_attempt_at' => null,
            ]);

        if ($failedRowCount === 0) {
            return false;
        }

        $notification = Notification::query()->findOrFail($notificationId);
        $this->restoreCorrelationId($notification);

        Log::error('A notification exhausted its delivery attempts.', [
            'notification_id' => $notification->id,
            'transaction_id' => $notification->transaction_id,
            'attempt' => $notification->attempts,
            'error' => $notification->last_error,
        ]);

        return true;
    }

    /**
     * @return 'retrying'|'failed'
     */
    private function recordFailedAttempt(Notification $notification, int $attemptNumber, Throwable $exception): string
    {
        $errorSummary = Str::limit($exception::class.': '.$exception->getMessage(), 1000);
        $logContext = ['notification_id' => $notification->id, 'transaction_id' => $notification->transaction_id, 'attempt' => $attemptNumber, 'error' => $errorSummary];

        if ($attemptNumber >= config()->integer('notifications.max_attempts')) {
            $this->recordOutcomeIfAttemptIsCurrent($notification->id, $attemptNumber, [
                'status' => NotificationStatus::Failed,
                'last_error' => $errorSummary,
                'failed_at' => now(),
                'next_attempt_at' => null,
            ]);

            Log::error('A notification exhausted its delivery attempts.', $logContext);

            return 'failed';
        }

        $nextAttemptAt = $this->calculateNextAttemptTime($attemptNumber);

        $this->recordOutcomeIfAttemptIsCurrent($notification->id, $attemptNumber, [
            'last_error' => $errorSummary,
            'next_attempt_at' => $nextAttemptAt,
        ]);

        Log::warning('A notification delivery attempt failed; it will be retried.', [...$logContext, 'retry_at' => $nextAttemptAt->toIso8601String()]);

        return 'retrying';
    }

    private function calculateNextAttemptTime(int $failedAttemptNumber): CarbonImmutable
    {
        /** @var list<int> $backoffSeconds */
        $backoffSeconds = config()->array('notifications.backoff_seconds');

        return now()->addSeconds($backoffSeconds[min($failedAttemptNumber, count($backoffSeconds)) - 1] ?? 60);
    }

    /**
     * @param  array<string, mixed>  $outcomeColumns
     */
    private function recordOutcomeIfAttemptIsCurrent(string $notificationId, int $attemptNumber, array $outcomeColumns): void
    {
        Notification::query()
            ->whereKey($notificationId)
            ->where('status', NotificationStatus::Pending)
            ->where('attempts', $attemptNumber)
            ->update($outcomeColumns);
    }
}
