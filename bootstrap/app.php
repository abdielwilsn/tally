<?php

use App\Exceptions\AddErrorDetails;
use App\Exceptions\BusinessException;
use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\LimitRequestBodySize;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // Each module registers its own routes from its service provider.
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First, so that every response and log line has the correlation ID.
        $middleware->prepend([AssignCorrelationId::class, LimitRequestBodySize::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => true);

        // Expected business refusals are not application errors: note them without a stack trace.
        $exceptions->report(function (BusinessException $exception): void {
            Log::info('Refused a request.', ['code' => $exception->errorCode()]);
        })->stop();

        // Route-model-binding misses would otherwise expose internal model class names.
        $exceptions->render(fn (NotFoundHttpException $exception) => response()->json([
            'message' => 'Resource not found.',
            'code' => 'not_found',
        ], 404));

        $exceptions->respond(new AddErrorDetails);
    })->create();
