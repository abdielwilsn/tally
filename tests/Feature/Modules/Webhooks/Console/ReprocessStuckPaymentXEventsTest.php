<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Modules\Ledger\Enums\EntryDirection;
use Modules\Ledger\LedgerPoster;
use Modules\Ledger\Models\LedgerAccount;
use Modules\Ledger\Models\Transaction;
use Modules\Wallets\Models\Wallet;

/**
 * Makes the next ledger posting crash between the debit and the credit,
 * which is how an event gets stuck in "received" in production.
 */
function crashNextLedgerPosting(): void
{
    app()->instance(LedgerPoster::class, new class extends LedgerPoster
    {
        protected function recordEntryAndUpdateBalance(Transaction $transaction, LedgerAccount $account, EntryDirection $direction, int $amount): void
        {
            if ($direction === EntryDirection::Credit) {
                throw new RuntimeException('Simulated crash between the debit and the credit.');
            }

            parent::recordEntryAndUpdateBalance($transaction, $account, $direction, $amount);
        }
    });
}

function restoreLedgerPoster(): void
{
    app()->forgetInstance(LedgerPoster::class);
}

function stuckBalance(Wallet $wallet): int
{
    return (int) DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance');
}

it('credits a deposit left in received by a crash once it is old enough', function () {
    $wallet = Wallet::factory()->create();
    crashNextLedgerPosting();
    $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-stuck'))->assertInternalServerError();
    restoreLedgerPoster();
    $this->travel(6)->minutes();

    $this->artisan('paymentx:reprocess-stuck')
        ->expectsTable(['Event ID', 'Outcome', 'Reason'], [['evt-stuck', 'processed', '']])
        ->assertSuccessful();

    expect(stuckBalance($wallet))->toBe(25000);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-stuck', 'status' => 'processed']);
});

it('credits only once when reprocessed again or redelivered afterwards', function () {
    $wallet = Wallet::factory()->create();
    $event = $this->paymentXEvent($wallet->id, eventId: 'evt-stuck');
    crashNextLedgerPosting();
    $this->sendPaymentXWebhook($event)->assertInternalServerError();
    restoreLedgerPoster();
    $this->travel(6)->minutes();

    $this->artisan('paymentx:reprocess-stuck')->assertSuccessful();
    $this->artisan('paymentx:reprocess-stuck')->expectsOutputToContain('No PaymentX events stuck')->assertSuccessful();
    $this->sendPaymentXWebhook($event)->assertOk()->assertJsonPath('data.status', 'processed');

    expect(stuckBalance($wallet))->toBe(25000)
        ->and(DB::table('deposits')->count())->toBe(1);
});

it('leaves recently received events to normal redelivery', function () {
    $wallet = Wallet::factory()->create();
    crashNextLedgerPosting();
    $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-recent'))->assertInternalServerError();
    restoreLedgerPoster();
    $this->travel(2)->minutes();

    $this->artisan('paymentx:reprocess-stuck')->expectsOutputToContain('No PaymentX events stuck for 5+ minutes')->assertSuccessful();

    expect(stuckBalance($wallet))->toBe(0);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-recent', 'status' => 'received']);
});

it('lists stuck events without processing them in a dry run', function () {
    $wallet = Wallet::factory()->create();
    crashNextLedgerPosting();
    $this->sendPaymentXWebhook($this->paymentXEvent($wallet->id, eventId: 'evt-stuck'))->assertInternalServerError();
    restoreLedgerPoster();
    $this->travel(6)->minutes();

    $this->artisan('paymentx:reprocess-stuck --dry-run')->expectsTable(['Event ID'], [['evt-stuck']])->assertSuccessful();

    expect(stuckBalance($wallet))->toBe(0);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-stuck', 'status' => 'received']);
});

it('reports failures, keeps going and leaves failed events received for the next run', function () {
    $first = Wallet::factory()->create();
    $second = Wallet::factory()->create();
    crashNextLedgerPosting();
    $this->sendPaymentXWebhook($this->paymentXEvent($first->id, ['reference' => 'DEP-1'], eventId: 'evt-1'))->assertInternalServerError();
    $this->sendPaymentXWebhook($this->paymentXEvent($second->id, ['reference' => 'DEP-2'], eventId: 'evt-2'))->assertInternalServerError();
    $this->travel(6)->minutes();

    $this->artisan('paymentx:reprocess-stuck')
        ->expectsTable(['Event ID', 'Outcome', 'Reason'], [['evt-1', 'failed', RuntimeException::class], ['evt-2', 'failed', RuntimeException::class]])
        ->assertFailed();

    expect(DB::table('webhook_events')->where('status', 'received')->count())->toBe(2)
        ->and(stuckBalance($first) + stuckBalance($second))->toBe(0);
});

it('is scheduled every five minutes without overlapping runs', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'paymentx:reprocess-stuck'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('runs at the next scheduled time after the scheduler is killed mid-run', function () {
    // The real cache store: the in-memory one keeps reporting a lock after it expires.
    config(['cache.default' => 'database']);
    $event = collect(app(Schedule::class)->events())
        ->firstOrFail(fn ($event) => str_contains((string) $event->command, 'paymentx:reprocess-stuck'));
    // A killed scheduler never releases the lock it took before starting the command.
    $event->mutex->create($event);

    expect($event->filtersPass(app()))->toBeFalse();
    // Just under five minutes: the lock was taken moments after the previous run was due.
    $this->travel(295)->seconds();
    expect($event->filtersPass(app()))->toBeTrue();
});
