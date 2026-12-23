<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Transaction notification delivery
    |--------------------------------------------------------------------------
    |
    | Notifications are written to an outbox in the same database transaction
    | as the money movement, then delivered by queue workers. The outbox row,
    | not the queue, is the source of truth: the sweeper re-queues any row
    | that is due, so a lost job or crashed worker only delays delivery.
    |
    */

    // Attempts before a notification is marked "failed" and left for an operator.
    'max_attempts' => max(1, (int) env('NOTIFICATIONS_MAX_ATTEMPTS', 5)),

    // Wait after the 1st, 2nd, ... failed attempt. The last value repeats if attempts outnumber it.
    'backoff_seconds' => array_map(
        intval(...),
        explode(',', (string) env('NOTIFICATIONS_BACKOFF_SECONDS', '60,300,900,3600')),
    ),

    // How long a worker owns a claimed notification. Must exceed the provider's
    // timeout: once it passes, the row is due again and another worker may retry it.
    'lease_seconds' => max(1, (int) env('NOTIFICATIONS_LEASE_SECONDS', 60)),

];
