<?php

namespace App\Modules\Deposits\Console;

use App\Modules\Deposits\Actions\ReceivePaymentXEvent;
use App\Modules\Deposits\Enums\WebhookEventStatus;
use App\Modules\Deposits\Models\WebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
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

    public function handle(ReceivePaymentXEvent $receivePaymentXEvent): int
    {
        $olderThanMinutes = max(1, (int) $this->option('older-than'));

        $stuckEventIds = WebhookEvent::query()
            ->where('status', WebhookEventStatus::Received)
            ->where('received_at', '<=', now()->subMinutes($olderThanMinutes))
            ->orderBy('received_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('event_id');

        if ($stuckEventIds->isEmpty()) {
            $this->info("No PaymentX events stuck for {$olderThanMinutes}+ minutes.");

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(['Event ID'], $stuckEventIds->map(fn (string $eventId): array => [$eventId])->all());

            return self::SUCCESS;
        }

        $rows = [];
        $failures = 0;

        foreach ($stuckEventIds as $eventId) {
            try {
                $event = $receivePaymentXEvent->process($eventId);
                $rows[] = [$eventId, $event->status->value, $event->outcome_reason->value ?? ''];

                Log::info('Reprocessed a stuck PaymentX event.', [
                    'event_id' => $eventId,
                    'status' => $event->status->value,
                    'deposit_transaction_id' => $event->deposit_transaction_id,
                ]);
            } catch (Throwable $exception) {
                $failures++;
                $rows[] = [$eventId, 'failed', $exception::class];

                // One bad event must not stop the others; it stays "received" for the next run.
                Log::error('Failed to reprocess a stuck PaymentX event.', [
                    'event_id' => $eventId,
                    'exception' => $exception,
                ]);
            }
        }

        $this->table(['Event ID', 'Outcome', 'Reason'], $rows);

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
