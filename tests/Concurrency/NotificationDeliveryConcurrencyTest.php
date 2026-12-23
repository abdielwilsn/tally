<?php

use App\Modules\Notifications\Actions\AttemptNotificationDelivery;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Support\Concurrency\AttemptNotificationDeliveryInProcess;

/**
 * @param  'before-send'|'after-send'|null  $crashWhen
 * @return list<string>
 */
function attemptDeliveryInProcesses(string $notificationId, int $workers, ?string $crashWhen = null): array
{
    $startAt = microtime(true) + 2.0;

    return array_values(Concurrency::driver('process')->run(array_map(
        fn (): Closure => (new AttemptNotificationDeliveryInProcess($notificationId, $startAt, $crashWhen))(...),
        range(1, $workers),
    )));
}

it('delivers once when several workers attempt the same notification at the same moment', function () {
    ['credit' => $notification] = $this->pendingTransferNotifications();

    $outcomes = attemptDeliveryInProcesses($notification->id, workers: 5);

    expect(collect($outcomes)->countBy()->sortKeys()->all())->toBe(['delivered' => 1, 'skipped' => 4])
        ->and($this->providerDeliveryCount($notification->id))->toBe(1)
        ->and($notification->refresh()->attempts)->toBe(1)
        ->and($notification->status->value)->toBe('delivered');
});

it('retries a notification whose worker crashed before sending once the lease expires', function () {
    ['credit' => $notification] = $this->pendingTransferNotifications();

    expect(fn () => attemptDeliveryInProcesses($notification->id, workers: 1, crashWhen: 'before-send'))
        ->toThrow(Exception::class, 'exit code [1]');

    expect($notification->refresh()->status->value)->toBe('pending')
        ->and($notification->attempts)->toBe(1)
        ->and($this->providerDeliveryCount($notification->id))->toBe(0)
        ->and(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('skipped');

    $this->travel(61)->seconds();

    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('delivered')
        ->and($this->providerDeliveryCount($notification->id))->toBe(1);
});

it('recognises the duplicate when a worker crashed after the provider accepted', function () {
    ['credit' => $notification, 'source' => $source, 'destination' => $destination] = $this->pendingTransferNotifications();

    expect(fn () => attemptDeliveryInProcesses($notification->id, workers: 1, crashWhen: 'after-send'))
        ->toThrow(Exception::class, 'exit code [1]');

    expect($notification->refresh()->status->value)->toBe('pending')
        ->and($this->providerDeliveryCount($notification->id))->toBe(1);

    $this->travel(61)->seconds();

    expect(app(AttemptNotificationDelivery::class)->handle($notification->id))->toBe('delivered')
        ->and($this->providerDeliveryCount($notification->id))->toBe(2)
        ->and(DB::table('simulated_provider_receipts')->count())->toBe(1)
        ->and($this->ledgerBalanceOf($source))->toBe(5000)
        ->and($this->ledgerBalanceOf($destination))->toBe(5000);
});
