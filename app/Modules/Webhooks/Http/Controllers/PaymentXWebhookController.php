<?php

namespace App\Modules\Webhooks\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Webhooks\Actions\ReceivePaymentXEvent;
use App\Modules\Webhooks\Enums\WebhookEventStatus;
use App\Modules\Webhooks\Enums\WebhookOutcomeReason;
use App\Modules\Webhooks\Exceptions\WebhookEventIdReused;
use App\Modules\Webhooks\Http\Requests\PaymentXWebhookRequest;
use App\Modules\Webhooks\Http\Resources\WebhookEventResource;
use Illuminate\Http\JsonResponse;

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
