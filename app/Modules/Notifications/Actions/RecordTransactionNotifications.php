<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Models\Transaction;
use App\Modules\Notifications\Enums\NotificationStatus;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Models\Notification;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

class RecordTransactionNotifications
{
    private const string EVENT = 'transaction.completed';

    public function __construct(private Dispatcher $bus) {}

    /**
     * Write the outbox rows for a money movement, inside its transaction.
     *
     * Because the rows commit or roll back with the money, a notification
     * exists exactly when the transaction does. Delivery jobs are queued only
     * after the commit, and a failure to queue them is logged, never thrown:
     * the money has already moved, and the sweeper queues any row left behind.
     *
     * @throws LogicException when called outside a database transaction
     */
    public function handle(Transaction $transaction, ?string $debitedWalletId = null, ?string $creditedWalletId = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Notifications must be recorded in the same transaction as the money movement.');
        }

        $recipients = array_filter([
            EntryDirection::Debit->value => $debitedWalletId,
            EntryDirection::Credit->value => $creditedWalletId,
        ]);

        $now = now();
        $rows = [];

        foreach ($recipients as $direction => $walletId) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'transaction_id' => $transaction->id,
                'wallet_id' => $walletId,
                'event' => self::EVENT,
                'direction' => $direction,
                'amount' => $transaction->amount,
                'status' => NotificationStatus::Pending->value,
                'next_attempt_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        Notification::query()->insert($rows);

        $notificationIds = array_column($rows, 'id');

        DB::afterCommit(fn () => $this->queueDelivery($notificationIds));
    }

    /**
     * @param  list<string>  $notificationIds
     */
    private function queueDelivery(array $notificationIds): void
    {
        foreach ($notificationIds as $notificationId) {
            try {
                $this->bus->dispatch(new DeliverNotification($notificationId));
            } catch (Throwable $exception) {
                Log::warning('Could not queue a notification; the sweeper will queue it.', [
                    'notification_id' => $notificationId,
                    'exception' => $exception,
                ]);
            }
        }
    }
}
