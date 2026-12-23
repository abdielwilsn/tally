<?php

namespace App\Modules\Deposits\Actions;

use App\Modules\Deposits\Enums\WebhookEventStatus;
use App\Modules\Deposits\Models\WebhookEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecoverStuckPaymentXEvents
{
    public function __construct(private ReceivePaymentXEvent $receivePaymentXEvent) {}

    /**
     * Find events a crash left in "received", oldest first.
     *
     * @return Collection<int, string> PaymentX event IDs
     */
    public function findStuckEventIds(int $olderThanMinutes, int $limit): Collection
    {
        return WebhookEvent::query()
            ->where('status', WebhookEventStatus::Received)
            ->where('received_at', '<=', now()->subMinutes($olderThanMinutes))
            ->orderBy('received_at')
            ->limit($limit)
            ->pluck('event_id');
    }

    /**
     * Decide each stuck event with the same locked, idempotent step as the
     * webhook.
     *
     * One bad event must not stop the others: its failure is logged and
     * returned, and it stays "received" for the next run.
     *
     * @param  Collection<int, string>  $stuckEventIds
     * @return list<array{eventId: string, eventOrException: WebhookEvent|Throwable}>
     */
    public function handle(Collection $stuckEventIds): array
    {
        $recoveryResults = [];

        foreach ($stuckEventIds as $eventId) {
            $recoveryResults[] = ['eventId' => $eventId, 'eventOrException' => $this->recoverEvent($eventId)];
        }

        return $recoveryResults;
    }

    private function recoverEvent(string $eventId): WebhookEvent|Throwable
    {
        try {
            $webhookEvent = $this->receivePaymentXEvent->processRecordedEvent($eventId);
        } catch (Throwable $exception) {
            Log::error('Failed to reprocess a stuck PaymentX event.', [
                'event_id' => $eventId,
                'exception' => $exception,
            ]);

            return $exception;
        }

        Log::info('Reprocessed a stuck PaymentX event.', [
            'event_id' => $eventId,
            'status' => $webhookEvent->status->value,
            'deposit_transaction_id' => $webhookEvent->deposit_transaction_id,
        ]);

        return $webhookEvent;
    }
}
