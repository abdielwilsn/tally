<?php

namespace App\Modules\Deposits\Exceptions;

use App\Exceptions\BusinessException;

class WebhookEventIdReused extends BusinessException
{
    public function __construct()
    {
        parent::__construct('This event ID was already received with a different payload.');
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'webhook_event_id_reused';
    }
}
