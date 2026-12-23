<?php

namespace Modules\Transfers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Transfers\Models\Transfer;

/**
 * @mixin Transfer
 */
class TransferResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->transaction_id,
            'status' => 'completed',
            'sourceWalletId' => $this->source_wallet_id,
            'destinationWalletId' => $this->destination_wallet_id,
            'amount' => $this->transaction->amount,
            'currency' => $this->transaction->currency,
            'reference' => $this->reference,
            'createdAt' => $this->transaction->created_at->toIso8601ZuluString(),
        ];
    }
}
