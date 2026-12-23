<?php

namespace App\Modules\Transfers\Exceptions;

use App\Exceptions\BusinessException;

class TransferReferenceConflict extends BusinessException
{
    public function __construct()
    {
        parent::__construct('This reference was already used for a different transfer from the source wallet.');
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'transfer_reference_conflict';
    }
}
