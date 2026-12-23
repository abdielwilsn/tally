<?php

namespace App\Modules\Webhooks\PaymentX;

/**
 * PaymentX signs the raw request body with HMAC-SHA256 and a shared secret,
 * and sends the lowercase hexadecimal digest in X-PaymentX-Signature.
 */
final class PaymentXSignature
{
    public const string HEADER = 'X-PaymentX-Signature';

    public static function sign(string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $rawBody, $secret);
    }

    /**
     * Constant-time comparison, so response timing reveals nothing about how
     * much of a forged signature was correct.
     */
    public static function matches(string $rawBody, string $signature, string $secret): bool
    {
        return hash_equals(self::sign($rawBody, $secret), strtolower(trim($signature)));
    }
}
