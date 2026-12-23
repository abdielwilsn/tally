<?php

namespace App\Modules\Deposits\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Deposits\Actions\ReceivePaymentXEvent;
use App\Modules\Deposits\Enums\WebhookEventStatus;
use App\Modules\Deposits\Enums\WebhookOutcomeReason;
use App\Modules\Deposits\Exceptions\WebhookEventIdReused;
use App\Modules\Deposits\Http\Requests\PaymentXWebhookRequest;
use App\Modules\Deposits\Http\Resources\WebhookEventResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

#[Group('Webhooks')]
class PaymentXWebhookController extends Controller
{
    /**
     * Receive a PaymentX event.
     *
     * The raw body must be signed with HMAC-SHA256 using the shared secret, and the hex
     * digest sent in `X-PaymentX-Signature` (generate one with `php artisan paymentx:sign`).
     * A missing or invalid signature returns `401`; nothing is recorded.
     *
     * Every signed event is recorded with its outcome in `data.status`:
     * `processed` (wallet credited), `duplicate` (that deposit reference was already
     * credited), `ignored` (event type other than `deposit.success`) — all `200` — or
     * `rejected` with a `reason`: `422` for `invalid_payload`, `deposit_not_successful`,
     * `unsupported_currency` or `wallet_not_found`, and `409` for
     * `conflicting_deposit_details`. Redelivering an event returns its recorded outcome
     * and never credits twice. Reusing an event ID with a different payload returns `409`.
     *
     * @throws WebhookEventIdReused
     */
    #[HeaderParameter('X-PaymentX-Signature', 'Hex HMAC-SHA256 of the raw request body.', required: true, type: 'string')]
    #[Response(200, 'Event recorded: processed, duplicate or ignored.', type: 'array{data: array{eventId: string, status: "processed"|"duplicate"|"ignored", reason: string|null, depositTransactionId: string|null, deliveryCount: int}}')]
    #[Response(401, 'Missing or invalid signature. Nothing is recorded.', type: 'array{message: string, code: "invalid_signature"}')]
    #[Response(413, 'Body larger than PAYMENTX_WEBHOOK_MAX_BYTES.', type: 'array{message: string, code: "payload_too_large"}')]
    #[Response(503, 'No webhook secret configured: every webhook is refused.', type: 'array{message: string, code: "webhook_not_configured"}')]
    public function store(PaymentXWebhookRequest $request, ReceivePaymentXEvent $receivePaymentXEvent): JsonResponse
    {
        $webhookEvent = $receivePaymentXEvent->handle($request->eventPayload());

        $httpStatus = match (true) {
            $webhookEvent->status !== WebhookEventStatus::Rejected => 200,
            $webhookEvent->outcome_reason === WebhookOutcomeReason::ConflictingDepositDetails => 409,
            default => 422,
        };

        return (new WebhookEventResource($webhookEvent))->response()->setStatusCode($httpStatus);
    }
}
