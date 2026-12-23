<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Notifications\Enums\NotificationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One wallet's notification about one committed transaction (the outbox).
 * Its ID is stable for its whole life and is sent to the provider as the
 * idempotency key, so a redelivery is recognised rather than repeated.
 * Rows are never deleted.
 *
 * @property string $id
 * @property string $transaction_id
 * @property string $wallet_id
 * @property string $event
 * @property EntryDirection $direction
 * @property int $amount
 * @property NotificationStatus $status
 * @property int $attempts
 * @property string|null $last_error
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Notification extends Model
{
    use HasUuids;

    /**
     * The body sent to the notification provider.
     *
     * @return array{event: string, transactionId: string, walletId: string, amount: int, type: string}
     */
    public function toProviderPayload(): array
    {
        return [
            'event' => $this->event,
            'transactionId' => $this->transaction_id,
            'walletId' => $this->wallet_id,
            'amount' => $this->amount,
            'type' => $this->direction->value,
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => EntryDirection::class,
            'amount' => 'integer',
            'status' => NotificationStatus::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
        ];
    }
}
