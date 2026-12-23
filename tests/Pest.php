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

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}
