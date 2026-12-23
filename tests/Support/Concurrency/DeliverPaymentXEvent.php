<?php

namespace Tests\Support\Concurrency;

use App\Modules\Webhooks\Actions\ReceivePaymentXEvent;
use Throwable;

/**
 * Delivers one PaymentX event inside a separate PHP process, starting at a
 * shared instant so deliveries reach PostgreSQL at the same moment.
 */
final readonly class DeliverPaymentXEvent
{
    /**
     * @param  array{eventId: string, eventType: string, data: array<string, mixed>}  $event
     */
    public function __construct(
        private array $event,
        private float $startAt,
    ) {}

    /**
     * @return array{status: string, depositTransactionId: string|null, error: string|null}
     */
    public function __invoke(): array
    {
        $receivePaymentXEvent = app(ReceivePaymentXEvent::class);

        usleep(max(0, (int) (($this->startAt - microtime(true)) * 1_000_000)));

        try {
            $webhookEvent = $receivePaymentXEvent->handle($this->event);

            return ['status' => $webhookEvent->status->value, 'depositTransactionId' => $webhookEvent->deposit_transaction_id, 'error' => null];
        } catch (Throwable $exception) {
            return ['status' => 'error', 'depositTransactionId' => null, 'error' => $exception::class.': '.$exception->getMessage()];
        }
    }
}
