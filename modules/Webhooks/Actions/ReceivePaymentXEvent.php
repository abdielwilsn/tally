<?php

namespace Modules\Webhooks\Actions;

use Illuminate\Container\Attributes\Tag;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Webhooks\Enums\WebhookEventStatus;
use Modules\Webhooks\Enums\WebhookOutcomeReason;
use Modules\Webhooks\Exceptions\WebhookEventIdReused;
use Modules\Webhooks\Handling\PaymentXEventHandler;
use Modules\Webhooks\Handling\WebhookEventOutcome;
use Modules\Webhooks\Models\WebhookEvent;

class ReceivePaymentXEvent
{
    private const string PROVIDER = 'paymentx';

    /** Retries for PostgreSQL deadlock or serialization failures. */
    private const int MAX_TRANSACTION_ATTEMPTS = 3;

    /**
     * @param  iterable<PaymentXEventHandler>  $eventHandlers  every handler other modules have tagged
     */
    public function __construct(#[Tag(PaymentXEventHandler::class)] private iterable $eventHandlers) {}

    /**
     * Record an authenticated PaymentX event, then decide it exactly once.
     *
     * Step 1 commits the event on its own, so even a crash mid-processing
     * leaves a trace (status "received"). Step 2 locks the event row and
     * runs the handler for its type inside one database transaction: either
     * the handler's changes and the outcome are both saved, or neither is.
     * A redelivery of a decided event returns the recorded outcome without
     * doing anything again.
     *
     * @param  array{eventId: string, eventType: string, data: array<string, mixed>}  $payload
     *
     * @throws WebhookEventIdReused when the event ID was seen with a different payload
     */
    public function handle(array $payload): WebhookEvent
    {
        $this->recordEvent($payload);

        $webhookEvent = $this->processRecordedEvent($payload['eventId']);

        Log::info('Handled a PaymentX event.', [
            'event_id' => $webhookEvent->event_id,
            'reference' => $webhookEvent->paymentReference(),
            'status' => $webhookEvent->status->value,
            'reason' => $webhookEvent->outcome_reason?->value,
            'deposit_transaction_id' => $webhookEvent->deposit_transaction_id,
            'delivery_count' => $webhookEvent->delivery_count,
        ]);

        return $webhookEvent;
    }

    /**
     * Decide a recorded event if it is still "received"; otherwise return its
     * recorded outcome. Safe to call repeatedly and concurrently for the same
     * event: the row lock lets exactly one caller decide it.
     */
    public function processRecordedEvent(string $eventId): WebhookEvent
    {
        return DB::transaction(function () use ($eventId): WebhookEvent {
            $webhookEvent = WebhookEvent::query()
                ->where('provider', self::PROVIDER)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($webhookEvent->status === WebhookEventStatus::Received) {
                $webhookEvent->recordOutcome($this->decideEventOutcome($webhookEvent));
            }

            return $webhookEvent;
        }, self::MAX_TRANSACTION_ATTEMPTS);
    }

    /**
     * Insert the event, or count a redelivery of an identical one.
     *
     * @param  array{eventId: string, eventType: string, data: array<string, mixed>}  $payload
     */
    private function recordEvent(array $payload): void
    {
        $payloadHash = hash('sha256', $this->toCanonicalJson($payload));

        $insertedRowCount = WebhookEvent::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'provider' => self::PROVIDER,
            'event_id' => $payload['eventId'],
            'event_type' => $payload['eventType'],
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'payload_hash' => $payloadHash,
            'correlation_id' => Context::get('correlation_id'),
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($insertedRowCount === 1) {
            return;
        }

        $recordedEvent = WebhookEvent::query()
            ->where('provider', self::PROVIDER)
            ->where('event_id', $payload['eventId'])
            ->firstOrFail();

        if (! hash_equals($recordedEvent->payload_hash, $payloadHash)) {
            Log::warning('PaymentX reused an event ID with a different payload; ignoring the new payload.', [
                'event_id' => $payload['eventId'],
                'reference' => $recordedEvent->paymentReference(),
            ]);

            throw new WebhookEventIdReused;
        }

        WebhookEvent::query()->whereKey($recordedEvent->id)->increment('delivery_count');
    }

    /**
     * Let the handler for the event's type decide it. Runs with the event row locked.
     */
    private function decideEventOutcome(WebhookEvent $webhookEvent): WebhookEventOutcome
    {
        foreach ($this->eventHandlers as $eventHandler) {
            if ($eventHandler->handledEventType() === $webhookEvent->event_type) {
                return $eventHandler->handle($webhookEvent->event_id, (array) ($webhookEvent->payload['data'] ?? []));
            }
        }

        return WebhookEventOutcome::ignored(WebhookOutcomeReason::UnsupportedEventType);
    }

    /**
     * JSON with object keys sorted at every level, so a redelivery that only
     * reorders keys or whitespace is recognised as the same payload.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function toCanonicalJson(array $payload): string
    {
        $sortKeysRecursively = function (array $unsortedArray) use (&$sortKeysRecursively): array {
            if (! array_is_list($unsortedArray)) {
                ksort($unsortedArray);
            }

            return array_map(fn (mixed $nestedValue): mixed => is_array($nestedValue) ? $sortKeysRecursively($nestedValue) : $nestedValue, $unsortedArray);
        };

        return json_encode($sortKeysRecursively($payload), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
