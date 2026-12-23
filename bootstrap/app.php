<?php

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // Each module registers its own routes from its service provider.
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => true);

        // Expected business refusals are not application errors.
        $exceptions->dontReport(BusinessException::class);

        // Route-model-binding misses would otherwise expose internal model class names.
        $exceptions->render(fn (NotFoundHttpException $exception) => response()->json([
            'message' => 'Resource not found.',
            'code' => 'not_found',
        ], 404));
    })->create();
