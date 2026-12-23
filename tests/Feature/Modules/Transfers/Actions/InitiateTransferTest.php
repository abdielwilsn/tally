<?php

use App\Modules\Customers\Models\Customer;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Ledger\LedgerPoster;
use App\Modules\Ledger\Models\Transaction;
use App\Modules\Transfers\Actions\InitiateTransfer;
use App\Modules\Transfers\Models\Transfer;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('surfaces a unique violation unrelated to the reference instead of reporting a reference conflict', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();
    $existingCustomer = Customer::factory()->create();
    $transactionsBefore = Transaction::query()->count();
    // Moves the money, then hits a unique index that has nothing to do with transfers.
    $this->app->instance(LedgerPoster::class, new class($existingCustomer->email) extends LedgerPoster
    {
        public function __construct(private string $takenEmail) {}

        public function postTransaction(TransactionType $transactionType, int $amount, string $debitAccountId, string $creditAccountId): Transaction
        {
            $transaction = parent::postTransaction($transactionType, $amount, $debitAccountId, $creditAccountId);

            Customer::query()->create(['name' => 'Duplicate', 'email' => $this->takenEmail]);

            return $transaction;
        }
    });

    $initiate = fn () => app(InitiateTransfer::class)->handle($source->id, $destination->id, 5000, 'TRF-2026-00001');

    expect($initiate)->toThrow(UniqueConstraintViolationException::class);
    expect(DB::table('ledger_accounts')->where('wallet_id', $source->id)->value('balance'))->toBe(10000)
        ->and(DB::table('ledger_accounts')->where('wallet_id', $destination->id)->value('balance'))->toBe(0)
        ->and(Transaction::query()->count())->toBe($transactionsBefore)
        ->and(Transfer::query()->count())->toBe(0);
});
