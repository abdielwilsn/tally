<?php

use App\Modules\Notifications\Actions\AttemptNotificationDelivery;
use App\Modules\Notifications\Delivery\SimulatedNotificationProvider;
use App\Modules\Notifications\Jobs\DeliverNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;

it('queues every pending notification that is due', function () {
    ['debit' => $debit, 'credit' => $credit] = $this->pendingTransferNotifications();

    $this->artisan('notifications:dispatch-due')->expectsOutput('Queued 2 due notification(s).')->assertSuccessful();

    Bus::assertDispatchedTimes(DeliverNotification::class, 4);
    expect(Bus::dispatched(DeliverNotification::class)->pluck('notificationId')->unique()->sort()->values()->all())
        ->toBe(collect([$debit->id, $credit->id])->sort()->values()->all());
});

it('skips notifications waiting out a backoff or already delivered', function () {
    ['debit' => $debit, 'credit' => $credit] = $this->pendingTransferNotifications();
    app(AttemptNotificationDelivery::class)->handle($debit->id);
    app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::DOWN);
    app(AttemptNotificationDelivery::class)->handle($credit->id);

    $this->artisan('notifications:dispatch-due')->expectsOutput('Queued 0 due notification(s).')->assertSuccessful();

    $this->travel(60)->seconds();
    $this->artisan('notifications:dispatch-due')->expectsOutput('Queued 1 due notification(s).')->assertSuccessful();
});

it('picks a notification up again once a crashed worker\'s lease expires', function () {
    ['credit' => $notification] = $this->pendingTransferNotifications();
    // What a worker that died right after claiming leaves behind: attempt taken, lease pushed forward, no outcome.
    $notification->forceFill(['attempts' => 1, 'next_attempt_at' => now()->addSeconds(60)])->save();

    $this->artisan('notifications:dispatch-due')->expectsOutput('Queued 1 due notification(s).');

    $this->travel(60)->seconds();
    $this->artisan('notifications:dispatch-due')->expectsOutput('Queued 2 due notification(s).');
});

it('is scheduled every minute without overlapping runs', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'notifications:dispatch-due'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
