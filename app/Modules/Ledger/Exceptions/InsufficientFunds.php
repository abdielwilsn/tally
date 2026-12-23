<?php

namespace App\Modules\Ledger\Exceptions;

use App\Exceptions\BusinessException;

class InsufficientFunds extends BusinessException
{
    public function __construct()
    {
        parent::__construct('The source wallet does not have enough funds for this transaction.');
    }

    public function httpStatus(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'insufficient_funds';
    }
}
