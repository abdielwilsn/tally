<?php

namespace App\Modules\Wallets\Http\Resources;

use App\Modules\Wallets\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Wallet
 */
class WalletResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customerId' => $this->customer_id,
            'currency' => $this->currency,
            'balance' => $this->ledgerAccount->balance,
            'createdAt' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
