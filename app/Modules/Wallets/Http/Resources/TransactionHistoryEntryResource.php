<?php

namespace App\Modules\Wallets\Http\Resources;

use App\Modules\Wallets\Queries\TransactionHistoryEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property TransactionHistoryEntry $resource
 */
class TransactionHistoryEntryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{id: string, transactionId: string, transactionType: string, type: string, amount: int, balanceAfter: int, currency: string, createdAt: string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The ledger entry's ID, as a string so 64-bit values survive JSON parsers that use floats. */
            'id' => (string) $this->resource->id,
            'transactionId' => $this->resource->transactionId,
            'transactionType' => $this->resource->transactionType->value,
            /** "debit" is money out of the wallet, "credit" is money in. */
            'type' => $this->resource->direction->value,
            /** Kobo. */
            'amount' => $this->resource->amount,
            /** The wallet's balance in kobo right after this entry. */
            'balanceAfter' => $this->resource->balanceAfter,
            'currency' => $this->resource->currency,
            /** ISO 8601, UTC. */
            'createdAt' => $this->resource->createdAt->toIso8601ZuluString(),
        ];
    }
}
