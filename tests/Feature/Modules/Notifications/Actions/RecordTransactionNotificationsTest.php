<?php

use App\Modules\Ledger\Actions\RecordOpeningBalance;
use App\Modules\Ledger\Exceptions\InsufficientFunds;
use App\Modules\Ledger\Models\Transaction;
use App\Modules\Notifications\Actions\RecordTransactionNotifications;
use App\Modules\Notifications\Delivery\SimulatedNotificationProvider;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Transfers\Actions\InitiateTransfer;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

it('notifies both wallets after a transfer with the documented payload', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();

    $transfer = app(InitiateTransfer::class)->handle($source->id, $destination->id, 5000, 'TRF-2026-00001')->transfer;

    $notifications = Notification::query()->orderBy('direction', 'desc')->get();
    expect($notifications->map->toProviderPayload()->all())->toBe([
        ['event' => 'transaction.completed', 'transactionId' => $transfer->transaction_id, 'walletId' => $source->id, 'amount' => 5000, 'type' => 'debit'],
        ['event' => 'transaction.completed', 'transactionId' => $transfer->transaction_id, 'walletId' => $destination->id, 'amount' => 5000, 'type' => 'credit'],
    ]);
    // The test queue runs jobs inline, so both were delivered once the transfer committed.
    expect($notifications->pluck('status.value')->all())->toBe(['delivered', 'delivered'])
        ->and($this->providerDeliveryCount($notifications[0]->id))->toBe(1)
        ->and($this->providerDeliveryCount($notifications[1]->id))->toBe(1);
});

it('notifies only the receiving wallet after a deposit', function () {
    $wallet = Wallet::factory()->create();

    $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id))->assertOk();

    expect(Notification::query()->sole()->toProviderPayload())->toMatchArray(['walletId' => $wallet->id, 'amount' => 25000, 'type' => 'credit']);
});

it('does not notify again for a replayed transfer or a redelivered deposit', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();
    $event = $this->paymentXEvent($destination->id);

    app(InitiateTransfer::class)->handle($source->id, $destination->id, 5000, 'TRF-2026-00001');
    app(InitiateTransfer::class)->handle($source->id, $destination->id, 5000, 'TRF-2026-00001');
    $this->sendPaymentXWebhook($event)->assertOk();
    $this->sendPaymentXWebhook($event)->assertOk();

    expect(Notification::query()->count())->toBe(3);
});

it('records nothing for a transfer that fails', function () {
    Bus::fake();
    $source = Wallet::factory()->withBalance(1000)->create();
    $destination = Wallet::factory()->create();

    expect(fn () => app(InitiateTransfer::class)->handle($source->id, $destination->id, 5000, 'TRF-2026-00001'))
        ->toThrow(InsufficientFunds::class);

    expect(Notification::query()->count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('queues delivery only after the transaction commits', function () {
    Bus::fake();
    $wallet = Wallet::factory()->create();

    DB::transaction(function () use ($wallet): void {
        $transaction = app(RecordOpeningBalance::class)->handle($wallet->ledgerAccount->id, 5000);
        app(RecordTransactionNotifications::class)->handle($transaction, creditedWalletId: $wallet->id);

        Bus::assertNothingDispatched();
    });

    Bus::assertDispatched(DeliverNotification::class, fn (DeliverNotification $job): bool => $job->notificationId === Notification::query()->sole()->id);
});

it('neither keeps the rows nor queues delivery when the transaction rolls back', function () {
    Bus::fake();
    $wallet = Wallet::factory()->create();

    try {
        DB::transaction(function () use ($wallet): void {
            $transaction = app(RecordOpeningBalance::class)->handle($wallet->ledgerAccount->id, 5000);
            app(RecordTransactionNotifications::class)->handle($transaction, creditedWalletId: $wallet->id);

            throw new RuntimeException('Something later in the transaction failed.');
        });
    } catch (RuntimeException) {
    }

    expect(Notification::query()->count())->toBe(0)
        ->and(Transaction::query()->where('type', 'opening_balance')->count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('keeps the transfer when queueing delivery fails, and the sweeper delivers later', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();
    $unavailableQueue = Mockery::mock(Dispatcher::class);
    $unavailableQueue->shouldReceive('dispatch')->andThrow(new RuntimeException('Queue unavailable.'));
    $this->app->instance(RecordTransactionNotifications::class, new RecordTransactionNotifications($unavailableQueue));

    $this->postJson('/transfers', [
        'sourceWalletId' => $source->id,
        'destinationWalletId' => $destination->id,
        'amount' => 5000,
        'reference' => 'TRF-2026-00001',
    ])->assertCreated();

    expect($this->ledgerBalanceOf($source))->toBe(5000)
        ->and($this->ledgerBalanceOf($destination))->toBe(5000)
        ->and(Notification::query()->pluck('status')->map->value->all())->toBe(['pending', 'pending']);

    $this->artisan('notifications:dispatch-due')->assertSuccessful();

    expect(Notification::query()->pluck('status')->map->value->all())->toBe(['delivered', 'delivered']);
});

it('keeps the transfer when the provider is down, leaving its notifications to be retried', function () {
    app(SimulatedNotificationProvider::class)->switchToMode(SimulatedNotificationProvider::DOWN);
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();

    $this->postJson('/transfers', [
        'sourceWalletId' => $source->id,
        'destinationWalletId' => $destination->id,
        'amount' => 5000,
        'reference' => 'TRF-2026-00001',
    ])->assertCreated();

    expect($this->ledgerBalanceOf($source))->toBe(5000)
        ->and($this->ledgerBalanceOf($destination))->toBe(5000);
    Notification::query()->get()->each(function (Notification $notification): void {
        expect($notification->status->value)->toBe('pending')
            ->and($notification->attempts)->toBe(1)
            ->and($notification->last_error)->toContain('Simulated provider outage');
    });
});
