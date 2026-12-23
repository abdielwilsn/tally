<?php

namespace App\Modules\Ledger\Enums;

/**
 * Platform-owned ledger accounts that form the other side of money entering
 * the system. They are created by migration and may carry negative balances.
 */
enum SystemAccount: string
{
    /** Funds owed to us by PaymentX for deposits it has confirmed. */
    case PaymentXClearing = 'paymentx_clearing';

    /** Source of opening balances for seeded or migrated wallets. */
    case OpeningBalance = 'opening_balance';
}
