<?php

namespace App\Modules\Customers\Exceptions;

use App\Exceptions\BusinessException;

class CustomerEmailAlreadyRegistered extends BusinessException
{
    public function __construct()
    {
        parent::__construct('A customer with this email address already exists.');
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'customer_email_taken';
    }
}
