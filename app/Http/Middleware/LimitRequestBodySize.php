<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses oversized bodies before anything parses, validates or hashes them.
 * Every request this API accepts is a small JSON object.
 */
class LimitRequestBodySize
{
    /**
     * @throws PostTooLargeException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (strlen($request->getContent()) > config()->integer('app.max_request_bytes')) {
            throw new PostTooLargeException('The request body is too large.');
        }

        return $next($request);
    }
}
