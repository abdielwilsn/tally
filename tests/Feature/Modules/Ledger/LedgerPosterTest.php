<?php

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Enums\SystemAccount;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Ledger\Exceptions\InsufficientFunds;
use App\Modules\Ledger\LedgerPoster;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\Transaction;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('debits one account, credits the other and records each running balance', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();

    $transaction = DB::transaction(fn () => app(LedgerPoster::class)->postTransaction(
        TransactionType::Transfer, 4000, $source->ledgerAccount->id, $destination->ledgerAccount->id,
    ));

    expect($transaction->entries()->orderBy('id')->get(['ledger_account_id', 'direction', 'amount', 'balance_after'])->toArray())->toBe([
        ['ledger_account_id' => $source->ledgerAccount->id, 'direction' => 'debit', 'amount' => 4000, 'balance_after' => 6000],
        ['ledger_account_id' => $destination->ledgerAccount->id, 'direction' => 'credit', 'amount' => 4000, 'balance_after' => 4000],
    ]);
    expect($source->ledgerAccount->refresh()->balance)->toBe(6000)
        ->and($destination->ledgerAccount->refresh()->balance)->toBe(4000);
});

it('refuses to take a customer wallet below zero and records nothing', function () {
    $source = Wallet::factory()->withBalance(3000)->create();
    $destination = Wallet::factory()->create();
    $transactionsBefore = DB::table('transactions')->count();

    $post = fn () => DB::transaction(fn () => app(LedgerPoster::class)->postTransaction(
        TransactionType::Transfer, 3001, $source->ledgerAccount->id, $destination->ledgerAccount->id,
    ));

    expect($post)->toThrow(InsufficientFunds::class);
    expect(DB::table('transactions')->count())->toBe($transactionsBefore)
        ->and($source->ledgerAccount->refresh()->balance)->toBe(3000);
});

it('lets a system account go negative as the other side of incoming money', function () {
    $wallet = Wallet::factory()->create();
    $clearing = LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing);

    DB::transaction(fn () => app(LedgerPoster::class)->postTransaction(
        TransactionType::Deposit, 25000, $clearing->id, $wallet->ledgerAccount->id,
    ));

    expect($clearing->refresh()->balance)->toBe(-25000)
        ->and($wallet->ledgerAccount->refresh()->balance)->toBe(25000);
});

it('refuses to post outside a database transaction', function () {
    $source = Wallet::factory()->withBalance(1000)->create();
    $destination = Wallet::factory()->create();
    // RefreshDatabase wraps each test in a transaction; leave it to see the guard.
    DB::rollBack();

    $post = fn () => app(LedgerPoster::class)->postTransaction(TransactionType::Transfer, 100, $source->ledgerAccount->id, $destination->ledgerAccount->id);

    expect($post)->toThrow(LogicException::class, 'must run inside a database transaction');
    DB::beginTransaction();
});

it('refuses a non-positive amount or a posting to the same account', function (int $amount, bool $sameAccount) {
    $source = Wallet::factory()->withBalance(1000)->create();
    $destination = Wallet::factory()->create();
    $creditAccountId = $sameAccount ? $source->ledgerAccount->id : $destination->ledgerAccount->id;

    $post = fn () => DB::transaction(fn () => app(LedgerPoster::class)->postTransaction(
        TransactionType::Transfer, $amount, $source->ledgerAccount->id, $creditAccountId,
    ));

    expect($post)->toThrow(InvalidArgumentException::class);
})->with([
    'zero amount' => [0, false],
    'negative amount' => [-100, false],
    'same account' => [100, true],
]);

it('posts several transactions inside one database transaction', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();
    $poster = app(LedgerPoster::class);

    DB::transaction(function () use ($poster, $source, $destination): void {
        $poster->postTransaction(TransactionType::Transfer, 1000, $source->ledgerAccount->id, $destination->ledgerAccount->id);
        $poster->postTransaction(TransactionType::Transfer, 2000, $source->ledgerAccount->id, $destination->ledgerAccount->id);
    });
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($destination->ledgerAccount->refresh()->balance)->toBe(3000);
});

it('fails before returning when a posting would not balance', function () {
    $source = Wallet::factory()->withBalance(10000)->create();
    $destination = Wallet::factory()->create();
    $skipsCredits = new class extends LedgerPoster
    {
        protected function recordEntryAndUpdateBalance(Transaction $transaction, LedgerAccount $account, EntryDirection $direction, int $amount): void
        {
            if ($direction === EntryDirection::Debit) {
                parent::recordEntryAndUpdateBalance($transaction, $account, $direction, $amount);
            }
        }
    };

    $post = fn () => DB::transaction(fn () => $skipsCredits->postTransaction(
        TransactionType::Transfer, 1000, $source->ledgerAccount->id, $destination->ledgerAccount->id,
    ));

    expect($post)->toThrow(QueryException::class, 'is unbalanced');
    expect($source->ledgerAccount->refresh()->balance)->toBe(10000);
});
