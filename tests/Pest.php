<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ResetsCommittedDatabase;
use Tests\Support\PaymentXWebhooks;
use Tests\Support\TransactionNotifications;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->use(PaymentXWebhooks::class)->in('Feature/Modules/Webhooks', 'Feature/Modules/Notifications');

pest()->use(TransactionNotifications::class)->in('Feature/Modules/Notifications', 'Concurrency');

// Concurrency tests run work in separate PHP processes, which can only see committed data.
pest()->extend(TestCase::class)
    ->use(ResetsCommittedDatabase::class)
    ->in('Concurrency');
