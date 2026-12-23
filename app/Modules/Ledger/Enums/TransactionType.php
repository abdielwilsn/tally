<?php

namespace App\Modules\Ledger\Enums;

enum TransactionType: string
{
    case Transfer = 'transfer';
    case Deposit = 'deposit';
    case OpeningBalance = 'opening_balance';
}
