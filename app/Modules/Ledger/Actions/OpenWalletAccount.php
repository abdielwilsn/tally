<?php

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Enums\LedgerAccountKind;
use App\Modules\Ledger\Models\LedgerAccount;

class OpenWalletAccount
{
    /**
     * Open the zero-balance ledger account that holds a wallet's funds.
     *
     * Must run inside the caller's database transaction so a wallet never
     * exists without its account.
     */
    public function handle(string $walletId): LedgerAccount
    {
        return LedgerAccount::query()->create([
            'kind' => LedgerAccountKind::CustomerWallet,
            'wallet_id' => $walletId,
        ]);
    }
}
