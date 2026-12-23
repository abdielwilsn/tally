<?php

namespace App\Modules\Wallets\Http\Resources;

use App\Modules\Wallets\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Wallet
 */
class WalletBalanceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'walletId' => $this->id,
            'balance' => $this->ledgerAccount->balance,
            'currency' => $this->currency,
        ];
    }
}
