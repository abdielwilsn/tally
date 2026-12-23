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

    private const string DEPOSIT_SUCCESS = 'deposit.success';

    /** Retries for PostgreSQL deadlock or serialization failures. */
    private const int ATTEMPTS = 3;

    public function __construct(
        private LedgerPoster $ledger,
        private RecordTransactionNotifications $notifications,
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
        $this->record($payload);

        return $this->process($payload['eventId']);
    }

    /**
     * Decide a recorded event if it is still "received"; otherwise return its
     * recorded outcome. Safe to call repeatedly and concurrently for the same
     * event: the row lock lets exactly one caller decide it.
     */
    public function process(string $eventId): WebhookEvent
    {
        return DB::transaction(function () use ($eventId): WebhookEvent {
            $event = WebhookEvent::query()
                ->where('provider', self::PROVIDER)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($event->status === WebhookEventStatus::Received) {
                $this->decide($event);
            }

            return $event;
        }, self::ATTEMPTS);
    }

    /**
     * Insert the event, or count a redelivery of an identical one.
     *
     * @param  array{eventId: string, eventType: string, data: array<string, mixed>}  $payload
     */
    private function record(array $payload): void
    {
        $payloadHash = hash('sha256', $this->canonicalJson($payload));

        $inserted = WebhookEvent::query()->insertOrIgnore([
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

        if ($inserted === 1) {
            return;
        }

        $existing = WebhookEvent::query()
            ->where('provider', self::PROVIDER)
            ->where('event_id', $payload['eventId'])
            ->firstOrFail();

        if (! hash_equals($existing->payload_hash, $payloadHash)) {
            Log::warning('PaymentX reused an event ID with a different payload; ignoring the new payload.', [
                'event_id' => $payload['eventId'],
            ]);

            throw new WebhookEventIdReused;
        }

        WebhookEvent::query()->whereKey($existing->id)->increment('delivery_count');
    }

    /**
     * Decide a newly received event. Runs with the event row locked.
     */
    private function decide(WebhookEvent $event): void
    {
        if ($event->event_type !== self::DEPOSIT_SUCCESS) {
            $event->recordOutcome(WebhookEventStatus::Ignored, WebhookOutcomeReason::UnsupportedEventType);

            return;
        }

        $validator = Validator::make((array) ($event->payload['data'] ?? []), [
            'reference' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\-]*\z/'],
            'walletId' => ['required', 'string', 'uuid'],
            'amount' => ['required', 'integer:strict', 'min:1'],
            'currency' => ['required', 'string'],
            'status' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            $this->reject($event, WebhookOutcomeReason::InvalidPayload, ['errors' => $validator->errors()->keys()]);

            return;
        }

        /** @var array{reference: string, walletId: string, amount: int, currency: string, status: string} $deposit */
        $deposit = $validator->validated();

        if ($deposit['status'] !== 'successful') {
            $this->reject($event, WebhookOutcomeReason::DepositNotSuccessful);

            return;
        }

        if ($deposit['currency'] !== 'NGN') {
            $this->reject($event, WebhookOutcomeReason::UnsupportedCurrency);

            return;
        }

        $wallet = Wallet::query()->with('ledgerAccount')->find($deposit['walletId']);

        if ($wallet === null) {
            $this->reject($event, WebhookOutcomeReason::WalletNotFound);

            return;
        }

        $this->credit($event, $wallet, $deposit);
    }

    /**
     * @param  array{reference: string, walletId: string, amount: int, currency: string, status: string}  $deposit
     */
    private function credit(WebhookEvent $event, Wallet $wallet, array $deposit): void
    {
        $clearingAccountId = LedgerAccount::system(SystemAccount::PaymentXClearing)->id;
        $walletAccountId = $wallet->ledgerAccount->id;

        // Lock before looking for an earlier credit of this deposit: a concurrent
        // event for the same reference (even with a different event ID) waits here,
        // then sees this one's committed deposit.
        $this->ledger->lockAccounts([$clearingAccountId, $walletAccountId]);

        $existing = Deposit::query()
            ->where('provider', self::PROVIDER)
            ->where('provider_reference', $deposit['reference'])
            ->first();

        if ($existing !== null) {
            $sameDeposit = $existing->wallet_id === $wallet->id
                && $existing->amount === $deposit['amount']
                && $existing->currency === $deposit['currency'];

            $sameDeposit
                ? $event->recordOutcome(WebhookEventStatus::Duplicate, depositTransactionId: $existing->transaction_id)
                : $this->reject($event, WebhookOutcomeReason::ConflictingDepositDetails, ['deposit_transaction_id' => $existing->transaction_id]);

            return;
        }

        $transaction = $this->ledger->post(
            TransactionType::Deposit,
            $deposit['amount'],
            debitAccountId: $clearingAccountId,
            creditAccountId: $walletAccountId,
        );

        Deposit::query()->create([
            'transaction_id' => $transaction->id,
            'provider' => self::PROVIDER,
            'provider_reference' => $deposit['reference'],
            'wallet_id' => $wallet->id,
            'amount' => $deposit['amount'],
            'currency' => $deposit['currency'],
        ]);

        $this->notifications->handle($transaction, creditedWalletId: $wallet->id);

        $event->recordOutcome(WebhookEventStatus::Processed, depositTransactionId: $transaction->id);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function reject(WebhookEvent $event, WebhookOutcomeReason $reason, array $context = []): void
    {
        $event->recordOutcome(WebhookEventStatus::Rejected, $reason);

        Log::warning('Rejected PaymentX deposit event.', [
            'event_id' => $event->event_id,
            'reason' => $reason->value,
            ...$context,
        ]);
    }

    /**
     * JSON with object keys sorted at every level, so a redelivery that only
     * reorders keys or whitespace is recognised as the same payload.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function canonicalJson(array $payload): string
    {
        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(fn (mixed $item): mixed => is_array($item) ? $sort($item) : $item, $value);
        };

        return json_encode($sort($payload), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
