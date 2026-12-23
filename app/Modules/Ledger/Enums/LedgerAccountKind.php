<?php

namespace App\Modules\Ledger\Enums;

enum LedgerAccountKind: string
{
    case CustomerWallet = 'customer_wallet';
    case System = 'system';
}
