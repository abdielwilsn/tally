<?php

use App\Modules\Webhooks\Enums\WebhookOutcomeReason;
use App\Modules\Webhooks\Handling\PaymentXEventHandler;
use App\Modules\Webhooks\Handling\WebhookEventOutcome;
use Illuminate\Support\Facades\DB;

it('gives an event to the handler tagged for its type and records the outcome it returns', function () {
    $refundHandler = new class implements PaymentXEventHandler
    {
        /** @var list<array{eventId: string, reference: mixed, transactionLevel: int}> */
        public array $handledEvents = [];

        public function handledEventType(): string
        {
            return 'refund.success';
        }

        public function handle(string $eventId, array $eventData): WebhookEventOutcome
        {
            $this->handledEvents[] = ['eventId' => $eventId, 'reference' => $eventData['reference'], 'transactionLevel' => DB::transactionLevel()];

            return WebhookEventOutcome::rejected(WebhookOutcomeReason::WalletNotFound);
        }
    };
    $this->app->instance('refund-handler', $refundHandler);
    $this->app->tag('refund-handler', PaymentXEventHandler::class);
    $transactionLevelOutsideRequest = DB::transactionLevel();

    $response = $this->sendPaymentXWebhook($this->paymentXEvent('any-wallet', ['reference' => 'REF-1'], eventId: 'evt-refund', eventType: 'refund.success'));

    $response->assertUnprocessable()->assertJsonPath('data.status', 'rejected');
    expect($refundHandler->handledEvents)->toBe([
        ['eventId' => 'evt-refund', 'reference' => 'REF-1', 'transactionLevel' => $transactionLevelOutsideRequest + 1],
    ]);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt-refund', 'status' => 'rejected', 'outcome_reason' => 'wallet_not_found']);
});
