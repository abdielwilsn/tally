<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request one ID that ties together its response, log lines,
 * background jobs, ledger transaction and webhook event.
 *
 * Laravel adds everything in Context to each log line and carries it into
 * queued jobs, so nothing else has to pass the ID along.
 */
class AssignCorrelationId
{
    public const string HEADER = 'X-Correlation-ID';

    public function handle(Request $request, Closure $next): Response
    {
        $correlationId = $this->correlationIdFromCaller($request) ?? (string) Str::uuid7();

        Context::add('correlation_id', $correlationId);

        $response = $next($request);
        $response->headers->set(self::HEADER, $correlationId);

        return $response;
    }

    /**
     * An ID the caller already uses for this request, such as one set by an API
     * gateway. Anything too long for the database column, or that could make
     * the logs misleading, is ignored and replaced.
     */
    private function correlationIdFromCaller(Request $request): ?string
    {
        $receivedId = $request->header(self::HEADER);

        return is_string($receivedId) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\-]{0,99}\z/', $receivedId) === 1
            ? $receivedId
            : null;
    }
}
