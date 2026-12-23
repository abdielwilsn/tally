<?php

namespace App\Modules\Deposits\Http\Middleware;

use App\Modules\Deposits\PaymentX\PaymentXSignature;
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
        $secret = config('services.paymentx.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            Log::critical('PaymentX webhook secret is not configured; refusing all PaymentX webhooks.');

            return $this->refuse('The webhook receiver is not configured.', 'webhook_not_configured', 503);
        }

        $rawBody = $request->getContent();

        if (strlen($rawBody) > (int) config('services.paymentx.webhook_max_bytes')) {
            return $this->refuse('The webhook body is too large.', 'payload_too_large', 413);
        }

        $signature = $request->header(PaymentXSignature::HEADER);

        if (! is_string($signature) || ! PaymentXSignature::matches($rawBody, $signature, $secret)) {
            // Never log the body or the received signature: neither is trustworthy.
            Log::warning('Rejected a PaymentX webhook with a missing or invalid signature.', [
                'ip' => $request->ip(),
                'body_bytes' => strlen($rawBody),
                'signature_present' => is_string($signature),
            ]);

            return $this->refuse('The webhook signature is missing or invalid.', 'invalid_signature', 401);
        }

        return $next($request);
    }

    private function refuse(string $message, string $code, int $status): Response
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }
}
