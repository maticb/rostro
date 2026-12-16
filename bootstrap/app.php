<?php

use App\Http\Middleware\ApiResponseHeaders;
use App\Http\Middleware\LimitApiRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Wrap even routing errors. Only matched API routes consume a quota.
        $middleware->prepend(ApiResponseHeaders::class);
        $middleware->api(prepend: LimitApiRequests::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, LimitApiRequests::class);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api', 'api/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if (! $request->is('api', 'api/*')) {
                return $response;
            }

            $status = $response->getStatusCode();
            $body = ['message' => Response::$statusTexts[$status] ?? 'Request failed'];
            if ($exception instanceof ValidationException) {
                $body['errors'] = $exception->errors();
            }

            // Keep framework headers such as Allow when replacing the error body.
            return $response instanceof JsonResponse
                ? $response->setData($body)
                : response()->json($body, $status);
        });
    })->create();
