<?php

namespace Modules\Webhooks\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Webhooks\Enums\WebhookEventStatus;
use Modules\Webhooks\Enums\WebhookOutcomeReason;
use Modules\Webhooks\Handling\WebhookEventOutcome;

/**
 * One authenticated delivery from a payment provider and what we decided
 * to do with it (the inbox). Rows are never deleted, so every webhook's
 * outcome stays traceable.
 *
 * @property string $id
 * @property string $provider
 * @property string $event_id
 * @property string $event_type
 * @property array<string, mixed> $payload
 * @property string $payload_hash
 * @property WebhookEventStatus $status
 * @property WebhookOutcomeReason|null $outcome_reason
 * @property string|null $deposit_transaction_id
 * @property int $delivery_count
 * @property string|null $correlation_id
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 */
#[Fillable(['provider', 'event_id', 'event_type', 'payload', 'payload_hash', 'correlation_id'])]
class WebhookEvent extends Model
{
    use HasUuids;

    /**
     * Record the decision for this event. Called once, while the row is locked.
     */
    public function recordOutcome(WebhookEventOutcome $outcome): void
    {
        $this->forceFill([
            'status' => $outcome->status,
            'outcome_reason' => $outcome->reason,
            'deposit_transaction_id' => $outcome->depositTransactionId,
            'processed_at' => now(),
        ])->save();
    }

    /**
     * PaymentX's own reference for the payment, for finding it in the logs.
     *
     * A rejected event can hold anything here, so it is shortened, and null if it is not text.
     */
    public function paymentReference(): ?string
    {
        $reference = $this->payload['data']['reference'] ?? null;

        return is_string($reference) ? Str::limit($reference, 100) : null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => WebhookEventStatus::class,
            'outcome_reason' => WebhookOutcomeReason::class,
            'delivery_count' => 'integer',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
