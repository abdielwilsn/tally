<?php

namespace App\Modules\Deposits\Enums;

enum WebhookOutcomeReason: string
{
    case UnsupportedEventType = 'unsupported_event_type';
    case InvalidPayload = 'invalid_payload';
    case DepositNotSuccessful = 'deposit_not_successful';
    case UnsupportedCurrency = 'unsupported_currency';
    case WalletNotFound = 'wallet_not_found';
    case ConflictingDepositDetails = 'conflicting_deposit_details';
}
