<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An expected, rule-based refusal (insufficient funds, a reused reference, ...).
 *
 * Business exceptions are rendered as controlled JSON responses with a stable
 * machine-readable code and are not reported as application errors.
 * Unexpected failures are anything else and surface as a generic 500.
 */
abstract class BusinessException extends RuntimeException
{
    /**
     * The HTTP status code returned to the client.
     */
    abstract public function httpStatus(): int;

    /**
     * A stable machine-readable error code, e.g. "insufficient_funds".
     */
    abstract public function errorCode(): string;

    /**
     * Render the exception as a JSON response.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode(),
        ], $this->httpStatus());
    }
}
