<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Consistent API error envelope: { "error": { "code", "message", "details"? } }
 */
$apiError = fn (string $code, string $message, int $status, array $extra = []) => response()->json([
    'error' => array_filter(['code' => $code, 'message' => $message, ...$extra], fn ($v) => $v !== null),
], $status);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // No proxy headers are trusted here. nginx sets the client address (REMOTE_ADDR) itself and
        // strips client-supplied X-Forwarded-* headers; see App\Http\VisitorKey and docs/deployment.md.
    })
    ->withExceptions(function (Exceptions $exceptions) use ($apiError): void {
        $isApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($isApi);

        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi, $apiError) {
            return $isApi($request)
                ? $apiError('validation_failed', 'The given data was invalid.', 422, ['details' => $e->errors()])
                : null;
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi, $apiError) {
            return $isApi($request) ? $apiError('unauthenticated', 'Authentication is required.', 401) : null;
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($isApi, $apiError) {
            return $isApi($request)
                ? $apiError('rate_limited', 'Too many requests. Please slow down.', 429)->withHeaders($e->getHeaders())
                : null;
        });

        $exceptions->render(function (NotFoundHttpException|ModelNotFoundException $e, Request $request) use ($isApi, $apiError) {
            if (! $isApi($request)) {
                return null;
            }
            $message = $e instanceof NotFoundHttpException && $e->getMessage() !== '' && ! str_contains($e->getMessage(), 'could not be found')
                ? $e->getMessage()
                : 'The requested resource was not found.';

            return $apiError('not_found', $message, 404);
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApi, $apiError) {
            if (! $isApi($request)) {
                return null;
            }
            $status = $e->getStatusCode();
            $message = $status < 500 && $e->getMessage() !== '' ? $e->getMessage() : 'Request could not be completed.';

            return $apiError($status < 500 ? 'request_error' : 'server_error', $message, $status);
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($isApi, $apiError) {
            if (! $isApi($request) || config('app.debug')) {
                return null;
            }

            return $apiError('server_error', 'An unexpected error occurred.', 500);
        });
    })->create();
