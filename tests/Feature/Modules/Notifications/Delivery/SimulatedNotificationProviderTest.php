<?php

use App\Modules\Notifications\Delivery\SimulatedNotificationProvider;
use App\Modules\Notifications\Exceptions\NotificationProviderUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @return array{event: string, transactionId: string, walletId: string, amount: int, type: string}
 */
function providerPayload(): array
{
    return ['event' => 'transaction.completed', 'transactionId' => (string) Str::uuid(), 'walletId' => (string) Str::uuid(), 'amount' => 5000, 'type' => 'credit'];
}

it('accepts a notification once and counts repeated IDs as duplicates', function () {
    $provider = app(SimulatedNotificationProvider::class);
    $notificationId = (string) Str::uuid();

    $provider->send($notificationId, providerPayload());
    $provider->send($notificationId, providerPayload());

    expect(DB::table('simulated_provider_receipts')->count())->toBe(1)
        ->and($this->providerDeliveryCount($notificationId))->toBe(2);
});

it('refuses everything while down and accepts again once back up', function () {
    $provider = app(SimulatedNotificationProvider::class);
    $provider->switchToMode(SimulatedNotificationProvider::DOWN);

    expect(fn () => $provider->send((string) Str::uuid(), providerPayload()))->toThrow(NotificationProviderUnavailable::class);

    $provider->switchToMode(SimulatedNotificationProvider::UP);
    $provider->send((string) Str::uuid(), providerPayload());

    expect(DB::table('simulated_provider_receipts')->count())->toBe(1);
});

it('refuses the configured number of sends when flaky, then recovers on its own', function () {
    $provider = app(SimulatedNotificationProvider::class);
    $provider->switchToMode(SimulatedNotificationProvider::FLAKY, failuresBeforeRecovery: 2);

    $outcomes = collect(range(1, 4))->map(function () use ($provider): string {
        try {
            $provider->send((string) Str::uuid(), providerPayload());

            return 'accepted';
        } catch (NotificationProviderUnavailable) {
            return 'refused';
        }
    });

    expect($outcomes->all())->toBe(['refused', 'refused', 'accepted', 'accepted'])
        ->and($provider->currentStatus())->toBe(['mode' => 'up', 'remainingFailures' => 0]);
});

it('switches mode from the command line and rejects unknown modes', function () {
    $this->artisan('notifications:provider flaky --failures=2')
        ->expectsOutput('Simulated provider is flaky (2 failure(s) left).')
        ->assertSuccessful();
    $this->artisan('notifications:provider')->expectsOutput('Simulated provider is flaky (2 failure(s) left).')->assertSuccessful();
    $this->artisan('notifications:provider sideways')->expectsOutput('Mode must be one of: up, down, flaky.')->assertFailed();
    $this->artisan('notifications:provider up')->expectsOutput('Simulated provider is up.')->assertSuccessful();
});
