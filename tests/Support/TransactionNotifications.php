<?php

namespace Tests\Support;

use App\Modules\Notifications\Models\Notification;
use App\Modules\Transfers\Actions\InitiateTransfer;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Creates real outbox rows through a real transfer, for tests about what
 * happens to notifications afterwards.
 */
trait TransactionNotifications
{
    /**
     * Make a 5,000 kobo transfer and return its two notifications, still
     * pending. The bus is faked first, so no delivery job runs on its own.
     *
     * @return array{debit: Notification, credit: Notification, source: Wallet, destination: Wallet}
     */
    protected function pendingTransferNotifications(): array
    {
        Bus::fake();

        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        app(InitiateTransfer::class)->handle($source->id, $destination->id, 5000, 'TRF-2026-00001');

        $notifications = Notification::query()->get()->keyBy(fn (Notification $notification): string => $notification->direction->value);

        return [
            'debit' => $notifications['debit'],
            'credit' => $notifications['credit'],
            'source' => $source,
            'destination' => $destination,
        ];
    }

    protected function ledgerBalanceOf(Wallet $wallet): int
    {
        return (int) DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance');
    }

    /**
     * How many times the simulated provider received this notification ID
     * (0 if never).
     */
    protected function providerDeliveryCount(string $notificationId): int
    {
        return (int) DB::table('simulated_provider_receipts')->where('notification_id', $notificationId)->value('delivery_count');
    }
}
