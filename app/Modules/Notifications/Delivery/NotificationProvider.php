<?php

namespace App\Modules\Notifications\Delivery;

/**
 * An external system that delivers notifications to customers.
 */
interface NotificationProvider
{
    /**
     * Hand one notification to the provider.
     *
     * The notification ID is the idempotency key: sending the same ID again
     * must not notify the customer twice. Returning normally means the
     * provider accepted it; any exception means it may not have.
     *
     * @param  array{event: string, transactionId: string, walletId: string, amount: int, type: string}  $payload
     */
    public function send(string $notificationId, array $payload): void;
}
