<?php

namespace Modules\Transfers\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Ledger\Enums\TransactionType;
use Modules\Ledger\Exceptions\InsufficientFunds;
use Modules\Ledger\LedgerPoster;
use Modules\Notifications\Actions\RecordTransactionNotifications;
use Modules\Transfers\Exceptions\TransferReferenceConflict;
use Modules\Transfers\Models\Transfer;
use Modules\Wallets\Models\Wallet;

class InitiateTransfer
{
    /**
     * How many times to run the transaction when PostgreSQL reports a
     * deadlock or serialization failure. Ordered locking makes deadlocks
     * between transfers unexpected; this is a safety net, not the mechanism.
     */
    private const int MAX_TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private LedgerPoster $ledgerPoster,
        private RecordTransactionNotifications $recordTransactionNotifications,
    ) {}

    /**
     * Move money between two wallets, idempotently.
     *
     * The (source wallet, reference) pair identifies the transfer. Retrying
     * with identical details returns the original transfer without moving
     * money again; reusing the reference with different details is refused.
     *
     * @throws InsufficientFunds
     * @throws TransferReferenceConflict
     */
    public function handle(string $sourceWalletId, string $destinationWalletId, int $amount, string $reference): TransferOutcome
    {
        if ($sourceWalletId === $destinationWalletId) {
            throw new InvalidArgumentException('A wallet cannot transfer to itself.');
        }

        $requestHash = $this->hashRequestDetails($destinationWalletId, $amount);

        try {
            $transferOutcome = DB::transaction(
                fn (): TransferOutcome => $this->executeTransferOnce($sourceWalletId, $destinationWalletId, $amount, $reference, $requestHash),
                self::MAX_TRANSACTION_ATTEMPTS,
            );
        } catch (UniqueConstraintViolationException $uniqueConstraintViolation) {
            // Not expected while the source-account lock serializes transfers from a
            // wallet; the (source_wallet_id, reference) unique index is the backstop
            // if that ever changes. The losing transaction has already rolled back.
            // If no earlier transfer exists, the violation came from some other index:
            // a real bug, so let it surface instead of disguising it as a 409.
            $transferOutcome = $this->findEarlierTransferOutcome($sourceWalletId, $reference, $requestHash) ?? throw $uniqueConstraintViolation;
        }

        Log::info($transferOutcome->wasReplayed ? 'Returned an earlier transfer for a repeated request.' : 'Completed a transfer.', [
            'transaction_id' => $transferOutcome->transfer->transaction_id,
            'reference' => $reference,
            'source_wallet_id' => $sourceWalletId,
            'destination_wallet_id' => $destinationWalletId,
        ]);

        return $transferOutcome;
    }

    private function executeTransferOnce(string $sourceWalletId, string $destinationWalletId, int $amount, string $reference, string $requestHash): TransferOutcome
    {
        $sourceAccountId = $this->ledgerAccountIdForWallet($sourceWalletId);
        $destinationAccountId = $this->ledgerAccountIdForWallet($destinationWalletId);

        // Take the locks before looking for an earlier attempt: a concurrent
        // identical request waits here, then finds this one's committed transfer.
        $this->ledgerPoster->lockAccounts([$sourceAccountId, $destinationAccountId]);

        if ($earlierTransferOutcome = $this->findEarlierTransferOutcome($sourceWalletId, $reference, $requestHash)) {
            return $earlierTransferOutcome;
        }

        $ledgerTransaction = $this->ledgerPoster->postTransaction(
            TransactionType::Transfer,
            $amount,
            debitAccountId: $sourceAccountId,
            creditAccountId: $destinationAccountId,
        );

        $transfer = Transfer::query()->create([
            'transaction_id' => $ledgerTransaction->id,
            'source_wallet_id' => $sourceWalletId,
            'destination_wallet_id' => $destinationWalletId,
            'reference' => $reference,
            'request_hash' => $requestHash,
        ]);

        $this->recordTransactionNotifications->handle($ledgerTransaction, debitedWalletId: $sourceWalletId, creditedWalletId: $destinationWalletId);

        return new TransferOutcome($transfer->setRelation('transaction', $ledgerTransaction), wasReplayed: false);
    }

    /**
     * @throws ModelNotFoundException<Wallet>
     */
    private function ledgerAccountIdForWallet(string $walletId): string
    {
        return Wallet::query()->with('ledgerAccount')->findOrFail($walletId)->ledgerAccount->id;
    }

    /**
     * The earlier transfer for this reference, if any.
     *
     * @throws TransferReferenceConflict when the reference was used with different details
     */
    private function findEarlierTransferOutcome(string $sourceWalletId, string $reference, string $requestHash): ?TransferOutcome
    {
        $earlierTransfer = Transfer::query()
            ->with('transaction')
            ->where('source_wallet_id', $sourceWalletId)
            ->where('reference', $reference)
            ->first();

        if ($earlierTransfer === null) {
            return null;
        }

        if (! hash_equals($earlierTransfer->request_hash, $requestHash)) {
            throw new TransferReferenceConflict;
        }

        return new TransferOutcome($earlierTransfer, wasReplayed: true);
    }

    /**
     * Fingerprint of the details a retry must repeat exactly. The source wallet
     * and reference are the idempotency key itself, so they are not included.
     */
    private function hashRequestDetails(string $destinationWalletId, int $amount): string
    {
        return hash('sha256', implode('|', [$destinationWalletId, $amount, 'NGN']));
    }
}
