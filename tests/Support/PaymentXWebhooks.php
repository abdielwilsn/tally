<?php

namespace Tests\Support;

use App\Modules\Deposits\PaymentX\PaymentXSignature;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds and sends PaymentX webhooks the way PaymentX would: a raw JSON body
 * signed with the shared secret.
 */
trait PaymentXWebhooks
{
    /**
     * @param  array<string, mixed>  $data  overrides for the deposit details
     * @return array{eventId: string, eventType: string, data: array<string, mixed>}
     */
    protected function paymentXEvent(string $walletId, array $data = [], ?string $eventId = null, string $eventType = 'deposit.success'): array
    {
        return [
            'eventId' => $eventId ?? 'evt-'.Str::lower(Str::random(10)),
            'eventType' => $eventType,
            'data' => [
                'reference' => 'DEP-2026-001',
                'walletId' => $walletId,
                'amount' => 25000,
                'currency' => 'NGN',
                'status' => 'successful',
                ...$data,
            ],
        ];
    }

    /**
     * @param  array<mixed>|string  $body  an event array, or the raw JSON text to send as-is
     * @return TestResponse<Response>
     */
    protected function sendPaymentXWebhook(array|string $body, ?string $signature = null): TestResponse
    {
        $rawBody = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
        $signature ??= PaymentXSignature::sign($rawBody, 'test-paymentx-secret');

        return $this->call('POST', '/webhooks/paymentx', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYMENTX_SIGNATURE' => $signature,
        ], content: $rawBody);
    }
}
