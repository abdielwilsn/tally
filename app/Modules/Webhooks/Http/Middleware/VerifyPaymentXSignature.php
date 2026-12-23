<?php

namespace App\Modules\Webhooks\Http\Middleware;

use App\Modules\Webhooks\PaymentX\PaymentXSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates PaymentX webhooks before anything else reads the request.
 *
 * Fails closed: with no secret configured, every webhook is refused rather
 * than accepted unsigned.
 */
class VerifyPaymentXSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $webhookSecret = config('services.paymentx.webhook_secret');

        if (! is_string($webhookSecret) || $webhookSecret === '') {
            Log::critical('PaymentX webhook secret is not configured; refusing all PaymentX webhooks.');

            return $this->refusalResponse('The webhook receiver is not configured.', 'webhook_not_configured', 503);
        }

        $rawBody = $request->getContent();

        if (strlen($rawBody) > (int) config('services.paymentx.webhook_max_bytes')) {
            return $this->refusalResponse('The webhook body is too large.', 'payload_too_large', 413);
        }

        $receivedSignature = $request->header(PaymentXSignature::HEADER);

        if (! is_string($receivedSignature) || ! PaymentXSignature::matches($rawBody, $receivedSignature, $webhookSecret)) {
            // Never log the body or the received signature: neither is trustworthy.
            Log::warning('Rejected a PaymentX webhook with a missing or invalid signature.', [
                'ip' => $request->ip(),
                'body_bytes' => strlen($rawBody),
                'signature_present' => is_string($receivedSignature),
            ]);

            return $this->refusalResponse('The webhook signature is missing or invalid.', 'invalid_signature', 401);
        }

        return $next($request);
    }

    private function refusalResponse(string $message, string $errorCode, int $httpStatus): Response
    {
        return response()->json(['message' => $message, 'code' => $errorCode], $httpStatus);
    }
}
