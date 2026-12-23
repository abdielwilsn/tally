<?php

use App\Modules\Notifications\Actions\AttemptNotificationDelivery;
use App\Modules\Notifications\Delivery\SimulatedNotificationProvider;
use App\Modules\Notifications\Models\Notification;

/**
 * Fails both notifications of a transfer on their only allowed attempt.
 *
 * @return array{debit: Notification, credit: Notification}
 */
function failBothNotifications(array $notifications): array
{
    config(['notifications.max_attempts' => 1]);
    app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::DOWN);
    app(AttemptNotificationDelivery::class)->handle($notifications['debit']->id);
    app(AttemptNotificationDelivery::class)->handle($notifications['credit']->id);
    app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::UP);

    return ['debit' => $notifications['debit']->refresh(), 'credit' => $notifications['credit']->refresh()];
}

it('returns every failed notification to pending with fresh attempts', function () {
    failBothNotifications($this->pendingTransferNotifications());

    $this->artisan('notifications:retry-failed')
        ->expectsOutput('Returned 2 notification(s) to pending; the sweeper will deliver them.')
        ->assertSuccessful();

    Notification::query()->get()->each(function (Notification $notification): void {
        expect($notification->status->value)->toBe('pending')
            ->and($notification->attempts)->toBe(0)
            ->and($notification->failed_at)->toBeNull()
            ->and(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('delivered');
    });
});

it('retries only the given notification', function () {
    ['debit' => $debit, 'credit' => $credit] = failBothNotifications($this->pendingTransferNotifications());

    $this->artisan('notifications:retry-failed', ['id' => $credit->id])->assertSuccessful();

    expect($credit->refresh()->status->value)->toBe('pending')
        ->and($debit->refresh()->status->value)->toBe('failed');
});

it('fails when the given notification is not a failed one', function () {
    ['credit' => $credit] = $this->pendingTransferNotifications();

    $this->artisan('notifications:retry-failed', ['id' => $credit->id])
        ->expectsOutput("No failed notification with ID {$credit->id}.")
        ->assertFailed();

    expect($credit->refresh()->status->value)->toBe('pending');
});
