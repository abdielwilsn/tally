<?php

namespace App\Modules\Deposits\Actions;

use App\Modules\Deposits\Enums\WebhookEventStatus;
use App\Modules\Deposits\Enums\WebhookOutcomeReason;
use App\Modules\Deposits\Exceptions\WebhookEventIdReused;
use App\Modules\Deposits\Models\Deposit;
use App\Modules\Deposits\Models\WebhookEvent;
use App\Modules\Ledger\Enums\SystemAccount;
use App\Modules\Ledger\Enums\TransactionType;
use App\Modules\Ledger\LedgerPoster;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Notifications\Actions\RecordTransactionNotifications;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ReceivePaymentXEvent
{
    private const string PROVIDER = 'paymentx';

    private const string DEPOSIT_SUCCESS_EVENT_TYPE = 'deposit.success';

    /** Retries for PostgreSQL deadlock or serialization failures. */
    private const int MAX_TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private LedgerPoster $ledgerPoster,
        private RecordTransactionNotifications $recordTransactionNotifications,
    ) {}

    /**
     * Record an authenticated PaymentX event, then decide it exactly once.
     *
     * Step 1 commits the event on its own, so even a crash mid-processing
     * leaves a trace (status "received"). Step 2 locks the event row and
     * decides it inside one database transaction together with any ledger
     * posting: either the wallet is credited and the event marked processed,
     * or neither happens. A redelivery of a decided event returns the
     * recorded outcome without doing anything again.
     *
     * @param  array{eventId: string, eventType: string, data: array<string, mixed>}  $payload
     *
     * @throws WebhookEventIdReused when the event ID was seen with a different payload
     */
    public function handle(array $payload): WebhookEvent
    {
        $this->recordEvent($payload);

        return $this->processRecordedEvent($payload['eventId']);
    }

    /**
     * Decide a recorded event if it is still "received"; otherwise return its
     * recorded outcome. Safe to call repeatedly and concurrently for the same
     * event: the row lock lets exactly one caller decide it.
     */
    public function processRecordedEvent(string $eventId): WebhookEvent
    {
        return DB::transaction(function () use ($eventId): WebhookEvent {
            $webhookEvent = WebhookEvent::query()
                ->where('provider', self::PROVIDER)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($webhookEvent->status === WebhookEventStatus::Received) {
                $this->decideEventOutcome($webhookEvent);
            }

            return $webhookEvent;
        }, self::MAX_TRANSACTION_ATTEMPTS);
    }

    /**
     * Insert the event, or count a redelivery of an identical one.
     *
     * @param  array{eventId: string, eventType: string, data: array<string, mixed>}  $payload
     */
    private function recordEvent(array $payload): void
    {
        $payloadHash = hash('sha256', $this->toCanonicalJson($payload));

        $insertedRowCount = WebhookEvent::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'provider' => self::PROVIDER,
            'event_id' => $payload['eventId'],
            'event_type' => $payload['eventType'],
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'payload_hash' => $payloadHash,
            'correlation_id' => Context::get('correlation_id'),
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($insertedRowCount === 1) {
            return;
        }

        $recordedEvent = WebhookEvent::query()
            ->where('provider', self::PROVIDER)
            ->where('event_id', $payload['eventId'])
            ->firstOrFail();

        if (! hash_equals($recordedEvent->payload_hash, $payloadHash)) {
            Log::warning('PaymentX reused an event ID with a different payload; ignoring the new payload.', [
                'event_id' => $payload['eventId'],
            ]);

            throw new WebhookEventIdReused;
        }

        WebhookEvent::query()->whereKey($recordedEvent->id)->increment('delivery_count');
    }

    /**
     * Decide a newly received event. Runs with the event row locked.
     */
    private function decideEventOutcome(WebhookEvent $webhookEvent): void
    {
        if ($webhookEvent->event_type !== self::DEPOSIT_SUCCESS_EVENT_TYPE) {
            $webhookEvent->recordOutcome(WebhookEventStatus::Ignored, WebhookOutcomeReason::UnsupportedEventType);

            return;
        }

        $depositValidator = Validator::make((array) ($webhookEvent->payload['data'] ?? []), [
            'reference' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\-]*\z/'],
            'walletId' => ['required', 'string', 'uuid'],
            'amount' => ['required', 'integer:strict', 'min:1'],
            'currency' => ['required', 'string'],
            'status' => ['required', 'string'],
        ]);

        if ($depositValidator->fails()) {
            $this->rejectEvent($webhookEvent, WebhookOutcomeReason::InvalidPayload, ['errors' => $depositValidator->errors()->keys()]);

            return;
        }

        /** @var array{reference: string, walletId: string, amount: int, currency: string, status: string} $depositDetails */
        $depositDetails = $depositValidator->validated();

        if ($depositDetails['status'] !== 'successful') {
            $this->rejectEvent($webhookEvent, WebhookOutcomeReason::DepositNotSuccessful);

            return;
        }

        if ($depositDetails['currency'] !== 'NGN') {
            $this->rejectEvent($webhookEvent, WebhookOutcomeReason::UnsupportedCurrency);

            return;
        }

        $wallet = Wallet::query()->with('ledgerAccount')->find($depositDetails['walletId']);

        if ($wallet === null) {
            $this->rejectEvent($webhookEvent, WebhookOutcomeReason::WalletNotFound);

            return;
        }

        $this->creditWallet($webhookEvent, $wallet, $depositDetails);
    }

    /**
     * @param  array{reference: string, walletId: string, amount: int, currency: string, status: string}  $depositDetails
     */
    private function creditWallet(WebhookEvent $webhookEvent, Wallet $wallet, array $depositDetails): void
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

            $isSameDeposit
                ? $webhookEvent->recordOutcome(WebhookEventStatus::Duplicate, depositTransactionId: $existingDeposit->transaction_id)
                : $this->rejectEvent($webhookEvent, WebhookOutcomeReason::ConflictingDepositDetails, ['deposit_transaction_id' => $existingDeposit->transaction_id]);

            return;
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

        $webhookEvent->recordOutcome(WebhookEventStatus::Processed, depositTransactionId: $ledgerTransaction->id);
    }

    /**
     * @param  array<string, mixed>  $logContext
     */
    private function rejectEvent(WebhookEvent $webhookEvent, WebhookOutcomeReason $rejectionReason, array $logContext = []): void
    {
        $webhookEvent->recordOutcome(WebhookEventStatus::Rejected, $rejectionReason);

        Log::warning('Rejected PaymentX deposit event.', [
            'event_id' => $webhookEvent->event_id,
            'reason' => $rejectionReason->value,
            ...$logContext,
        ]);
    }

    /**
     * JSON with object keys sorted at every level, so a redelivery that only
     * reorders keys or whitespace is recognised as the same payload.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function toCanonicalJson(array $payload): string
    {
        $sortKeysRecursively = function (array $unsortedArray) use (&$sortKeysRecursively): array {
            if (! array_is_list($unsortedArray)) {
                ksort($unsortedArray);
            }

            return array_map(fn (mixed $nestedValue): mixed => is_array($nestedValue) ? $sortKeysRecursively($nestedValue) : $nestedValue, $unsortedArray);
        };

        return json_encode($sortKeysRecursively($payload), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
