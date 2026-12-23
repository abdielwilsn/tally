<?php

namespace App\Modules\Deposits\Actions;

use App\Modules\Deposits\Models\Deposit;
use App\Modules\Ledger\Enums\SystemAccount;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Ledger\LedgerPoster;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Notifications\Actions\RecordTransactionNotifications;
use App\Modules\Wallets\Models\Wallet;
use App\Modules\Webhooks\Enums\WebhookOutcomeReason;
use App\Modules\Webhooks\Handling\PaymentXEventHandler;
use App\Modules\Webhooks\Handling\WebhookEventOutcome;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CreditPaymentXDeposit implements PaymentXEventHandler
{
    private const string PROVIDER = 'paymentx';

    public function __construct(
        private LedgerPoster $ledgerPoster,
        private RecordTransactionNotifications $recordTransactionNotifications,
    ) {}

    public function handledEventType(): string
    {
        return 'deposit.success';
    }

    /**
     * Credit the deposit to its wallet, unless it is invalid or was already
     * credited.
     */
    public function handle(string $eventId, array $eventData): WebhookEventOutcome
    {
        $depositValidator = Validator::make($eventData, [
            'reference' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\-]*\z/'],
            'walletId' => ['required', 'string', 'uuid'],
            'amount' => ['required', 'integer:strict', 'min:1'],
            'currency' => ['required', 'string'],
            'status' => ['required', 'string'],
        ]);

        if ($depositValidator->fails()) {
            return $this->rejectDeposit($eventId, WebhookOutcomeReason::InvalidPayload, ['errors' => $depositValidator->errors()->keys()]);
        }

        /** @var array{reference: string, walletId: string, amount: int, currency: string, status: string} $depositDetails */
        $depositDetails = $depositValidator->validated();

        if ($depositDetails['status'] !== 'successful') {
            return $this->rejectDeposit($eventId, WebhookOutcomeReason::DepositNotSuccessful);
        }

        if ($depositDetails['currency'] !== 'NGN') {
            return $this->rejectDeposit($eventId, WebhookOutcomeReason::UnsupportedCurrency);
        }

        $wallet = Wallet::query()->with('ledgerAccount')->find($depositDetails['walletId']);

        if ($wallet === null) {
            return $this->rejectDeposit($eventId, WebhookOutcomeReason::WalletNotFound);
        }

        return $this->creditWalletOnce($eventId, $wallet, $depositDetails);
    }

    /**
     * @param  array{reference: string, walletId: string, amount: int, currency: string, status: string}  $depositDetails
     */
    private function creditWalletOnce(string $eventId, Wallet $wallet, array $depositDetails): WebhookEventOutcome
    {
        $clearingAccountId = LedgerAccount::findSystemAccount(SystemAccount::PaymentXClearing)->id;
        $walletAccountId = $wallet->ledgerAccount->id;

        // Lock before looking for an earlier credit of this deposit: a concurrent
        // event for the same reference (even with a different event ID) waits here,
        // then sees this one's committed deposit.
        $this->ledgerPoster->lockAccounts([$clearingAccountId, $walletAccountId]);

        $existingDeposit = Deposit::query()
            ->where('provider', self::PROVIDER)
            ->where('provider_reference', $depositDetails['reference'])
            ->first();

        if ($existingDeposit !== null) {
            $isSameDeposit = $existingDeposit->wallet_id === $wallet->id
                && $existingDeposit->amount === $depositDetails['amount']
                && $existingDeposit->currency === $depositDetails['currency'];

            return $isSameDeposit
                ? WebhookEventOutcome::duplicateOf($existingDeposit->transaction_id)
                : $this->rejectDeposit($eventId, WebhookOutcomeReason::ConflictingDepositDetails, ['deposit_transaction_id' => $existingDeposit->transaction_id]);
        }

        $ledgerTransaction = $this->ledgerPoster->postTransaction(
            TransactionType::Deposit,
            $depositDetails['amount'],
            debitAccountId: $clearingAccountId,
            creditAccountId: $walletAccountId,
        );

        Deposit::query()->create([
            'transaction_id' => $ledgerTransaction->id,
            'provider' => self::PROVIDER,
            'provider_reference' => $depositDetails['reference'],
            'wallet_id' => $wallet->id,
            'amount' => $depositDetails['amount'],
            'currency' => $depositDetails['currency'],
        ]);

        $this->recordTransactionNotifications->handle($ledgerTransaction, creditedWalletId: $wallet->id);

        return WebhookEventOutcome::processed($ledgerTransaction->id);
    }

    /**
     * @param  array<string, mixed>  $logContext
     */
    private function rejectDeposit(string $eventId, WebhookOutcomeReason $rejectionReason, array $logContext = []): WebhookEventOutcome
    {
        Log::warning('Rejected PaymentX deposit event.', [
            'event_id' => $eventId,
            'reason' => $rejectionReason->value,
            ...$logContext,
        ]);

        return WebhookEventOutcome::rejected($rejectionReason);
    }
}
