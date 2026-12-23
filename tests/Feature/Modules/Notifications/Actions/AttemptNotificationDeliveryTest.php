<?php

use Illuminate\Support\Facades\DB;
use Modules\Notifications\Actions\AttemptNotificationDelivery;
use Modules\Notifications\Delivery\NotificationProvider;
use Modules\Notifications\Delivery\SimulatedNotificationProvider;
use Modules\Notifications\Exceptions\NotificationProviderUnavailable;

it('delivers a pending notification and skips any later attempt', function () {
    ['credit' => $notification] = $this->pendingTransferNotifications();

    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('delivered')
        ->and(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('skipped');

    $notification->refresh();
    expect($notification->status->value)->toBe('delivered')
        ->and($notification->attempts)->toBe(1)
        ->and($notification->delivered_at)->not->toBeNull()
        ->and($this->providerDeliveryCount($notification->id))->toBe(1);
});

it('retries a failed attempt after the configured backoff', function () {
    $this->freezeTime();
    config(['notifications.backoff_seconds' => [120]]);
    ['credit' => $notification] = $this->pendingTransferNotifications();
    app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::FLAKY, failuresBeforeRecovery: 1);

    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('retrying');

    $notification->refresh();
    expect($notification->status->value)->toBe('pending')
        ->and($notification->attempts)->toBe(1)
        ->and($notification->last_error)->toBe(NotificationProviderUnavailable::class.': Simulated temporary provider failure.')
        ->and($notification->next_attempt_at->toIso8601String())->toBe(now()->addSeconds(120)->toIso8601String());

    $this->travel(119)->seconds();
    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('skipped');

    $this->travel(1)->seconds();
    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('delivered')
        ->and($notification->refresh()->attempts)->toBe(2);
});

it('marks a notification failed once it exhausts its attempts, without touching balances', function () {
    config(['notifications.max_attempts' => 3, 'notifications.backoff_seconds' => [60, 300]]);
    ['credit' => $notification, 'source' => $source, 'destination' => $destination] = $this->pendingTransferNotifications();
    app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::DOWN);
    $attempt = app(AttemptNotificationDelivery::class);

    $outcomes = [$attempt->handle($notification->id)];
    $this->travel(60)->seconds();
    $outcomes[] = $attempt->handle($notification->id);
    $this->travel(300)->seconds();
    $outcomes[] = $attempt->handle($notification->id);
    $this->travel(1)->hour();
    $outcomes[] = $attempt->handle($notification->id);

    $notification->refresh();
    expect($outcomes)->toBe(['retrying', 'retrying', 'failed', 'skipped'])
        ->and($notification->status->value)->toBe('failed')
        ->and($notification->attempts)->toBe(3)
        ->and($notification->failed_at)->not->toBeNull()
        ->and($notification->next_attempt_at)->toBeNull()
        ->and($notification->last_error)->toContain('Simulated provider outage')
        ->and($this->ledgerBalanceOf($source))->toBe(5000)
        ->and($this->ledgerBalanceOf($destination))->toBe(5000);
});

it('marks a notification failed when the worker died on its last attempt', function () {
    config(['notifications.max_attempts' => 3]);
    ['credit' => $notification] = $this->pendingTransferNotifications();
    // What a worker that died during attempt 3 leaves behind: attempt taken, lease pushed forward, no outcome.
    $notification->forceFill(['attempts' => 3, 'last_error' => 'Provider timed out.', 'next_attempt_at' => now()->addSeconds(60)])->save();

    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('skipped');
    $this->travel(60)->seconds();
    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('failed');

    $notification->refresh();
    expect($notification->status->value)->toBe('failed')
        ->and($notification->attempts)->toBe(3)
        ->and($notification->failed_at)->not->toBeNull()
        ->and($notification->next_attempt_at)->toBeNull()
        ->and($notification->last_error)->toBe('Attempt limit reached without a confirmed delivery. Last recorded error: Provider timed out.')
        ->and($this->providerDeliveryCount($notification->id))->toBe(0);
});

it('repeats the last backoff value when attempts outnumber it', function () {
    $this->freezeTime();
    config(['notifications.max_attempts' => 5, 'notifications.backoff_seconds' => [60]]);
    ['credit' => $notification] = $this->pendingTransferNotifications();
    app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::DOWN);

    app(AttemptNotificationDelivery::class)->handle($notification->id);
    $this->travel(60)->seconds();
    app(AttemptNotificationDelivery::class)->handle($notification->id);

    expect($notification->refresh()->next_attempt_at->toIso8601String())->toBe(now()->addSeconds(60)->toIso8601String());
});

it('does not let a worker whose lease ran out overwrite the attempt that replaced it', function () {
    $this->freezeTime();
    config(['notifications.backoff_seconds' => [60, 300]]);
    ['credit' => $notification] = $this->pendingTransferNotifications();
    // Worker A's provider call hangs past the lease. Meanwhile worker B claims attempt 2,
    // which fails and schedules its retry. Then A's call finally errors too.
    $this->app->instance(NotificationProvider::class, new class($this) implements NotificationProvider
    {
        public function __construct(private object $test) {}

        public function send(string $notificationId, array $payload): void
        {
            $this->test->travel(61)->seconds();
            app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::DOWN);
            $workerB = new AttemptNotificationDelivery(app(SimulatedNotificationProvider::class));
            expect($workerB->handle($notificationId))->toBe('retrying');

            throw new NotificationProviderUnavailable('Worker A timed out.');
        }
    });

    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('retrying');

    $notification->refresh();
    expect($notification->attempts)->toBe(2)
        ->and($notification->last_error)->toContain('Simulated provider outage')
        ->and($notification->next_attempt_at->toIso8601String())->toBe(now()->addSeconds(300)->toIso8601String());
});

it('recognises a redelivery when the provider accepted but the worker saw an error', function () {
    ['credit' => $notification] = $this->pendingTransferNotifications();
    // The provider stores the notification, then the response is lost (a timeout).
    $this->app->instance(NotificationProvider::class, new class implements NotificationProvider
    {
        public function send(string $notificationId, array $payload): void
        {
            app(SimulatedNotificationProvider::class)->send($notificationId, $payload);

            throw new NotificationProviderUnavailable('Response lost.');
        }
    });
    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('retrying');
    $this->app->forgetInstance(NotificationProvider::class);
    $this->travel(60)->seconds();

    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('delivered')
        ->and($this->providerDeliveryCount($notification->id))->toBe(2)
        ->and(DB::table('simulated_provider_receipts')->count())->toBe(1);
});
