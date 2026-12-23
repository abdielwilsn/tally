<?php

namespace App\Modules\Webhooks\Console;

use App\Modules\Webhooks\Actions\RecoverStuckPaymentXEvents;
use Illuminate\Console\Command;
use Throwable;

/**
 * Recovers deposits whose processing crashed and that PaymentX never
 * redelivered.
 *
 * A crash leaves the event recorded as "received" with no money moved.
 * This runs the same locked, idempotent decision step as the webhook, so it
 * is safe alongside live deliveries: whichever gets the event's row lock
 * first decides it, and the other sees the outcome.
 */
class ReprocessStuckPaymentXEvents extends Command
{
    protected $signature = 'paymentx:reprocess-stuck
        {--older-than=5 : Only events received at least this many minutes ago}
        {--limit=100 : Maximum events to process in one run}
        {--dry-run : List the stuck events without processing them}';

    protected $description = 'Decide PaymentX events left in "received" by a crash during processing';

    public function handle(RecoverStuckPaymentXEvents $recoverStuckPaymentXEvents): int
    {
        $olderThanMinutes = max(1, (int) $this->option('older-than'));

        $stuckEventIds = $recoverStuckPaymentXEvents->findStuckEventIds($olderThanMinutes, limit: max(1, (int) $this->option('limit')));

        if ($stuckEventIds->isEmpty()) {
            $this->info("No PaymentX events stuck for {$olderThanMinutes}+ minutes.");

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(['Event ID'], $stuckEventIds->map(fn (string $eventId): array => [$eventId])->all());

            return self::SUCCESS;
        }

        $outcomeRows = [];
        $failedEventCount = 0;

        foreach ($recoverStuckPaymentXEvents->handle($stuckEventIds) as ['eventId' => $eventId, 'eventOrException' => $eventOrException]) {
            if ($eventOrException instanceof Throwable) {
                $failedEventCount++;
                $outcomeRows[] = [$eventId, 'failed', $eventOrException::class];

                continue;
            }

            $outcomeRows[] = [$eventId, $eventOrException->status->value, $eventOrException->outcome_reason->value ?? ''];
        }

        $this->table(['Event ID', 'Outcome', 'Reason'], $outcomeRows);

        return $failedEventCount === 0 ? self::SUCCESS : self::FAILURE;
    }
}
