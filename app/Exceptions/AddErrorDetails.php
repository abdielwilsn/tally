<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Completes every error response with a stable, machine-readable code.
 *
 * Business refusals already carry their own code. For everything else the
 * code comes from the HTTP status. Unexpected failures also include the
 * correlation ID, so a caller can quote it and we can find the cause in the
 * logs without revealing anything about it in the response.
 */
class AddErrorDetails
{
    /** @var array<int, string> */
    private const array CODES_BY_STATUS = [
        400 => 'bad_request',
        404 => 'not_found',
        405 => 'method_not_allowed',
        413 => 'payload_too_large',
        422 => 'validation_failed',
        503 => 'service_unavailable',
    ];

    public function __invoke(Response $response): Response
    {
        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $httpStatus = $response->getStatusCode();
        $isServerError = $httpStatus >= 500;

        /** @var array<string, mixed> $responseBody */
        $responseBody = $response->getData(assoc: true);
        $responseBody['code'] ??= self::CODES_BY_STATUS[$httpStatus] ?? ($isServerError ? 'server_error' : 'request_refused');

        if ($isServerError) {
            $responseBody['correlationId'] = Context::get('correlation_id');
        }

        return $response->setData($responseBody);
    }
}
