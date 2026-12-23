<?php

namespace App\Modules\Deposits\Http\Resources;

use App\Modules\Deposits\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WebhookEvent
 */
class WebhookEventResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'eventId' => $this->event_id,
            'status' => $this->status->value,
            'reason' => $this->outcome_reason?->value,
            'depositTransactionId' => $this->deposit_transaction_id,
            'deliveryCount' => $this->delivery_count,
        ];
    }
}
