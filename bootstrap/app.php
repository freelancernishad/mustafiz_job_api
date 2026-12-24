<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up'
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(\Illuminate\Http\Middleware\HandleCors::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->append(\App\Http\Middleware\WhitelistOriginMiddleware::class);
        $middleware->append(\App\Http\Middleware\ApiResponse::class);
        // Per-route throttle buckets (default Laravel key is IP-only, so
        // all throttled endpoints shared one counter per IP).
        $middleware->alias(['throttle' => \App\Http\Middleware\ThrottleRequests::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // API errors are generic JSON — never SQL/trace/path details (#44/#94),
        // even if APP_DEBUG is accidentally on. Details go to the log only.
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (!$request->is('api/*') && !$request->expectsJson()) {
                return null;
            }

            $envelope = function (string $message, int $status, array $extra = []) {
                $inner = array_merge(['success' => false, 'message' => $message], $extra);
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'data' => $inner,
                    'isError' => true,
                    'error' => ['code' => $status, 'message' => $message, 'errMsg' => $message, 'errors' => $extra['errors'] ?? null],
                    'status_code' => $status,
                ], $status);
            };

            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return $envelope('Validation failed.', 422, ['errors' => $e->errors()]);
            }

            if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                || $e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                return $envelope('Resource not found.', 404);
            }

            if ($e instanceof \Illuminate\Auth\AuthenticationException) {
                return $envelope('Unauthenticated.', 401);
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                return $envelope($status === 503 && $e->getMessage() !== '' ? $e->getMessage() : ($status === 429 ? 'Too many requests. Please try again later.'
                    : (\Symfony\Component\HttpFoundation\Response::$statusTexts[$status] ?? 'Request failed.')), $status);
            }

            // Value too long (22001), number out of range (22003) or bad date (22007) for its column.
            if ($e instanceof \Illuminate\Database\QueryException
                && in_array((string) $e->getCode(), ['22001', '22003', '22007'], true)) {
                return $envelope('One of the values is too long or out of range.', 422);
            }

            \Illuminate\Support\Facades\Log::error('Unhandled API exception', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'path' => $request->path(),
            ]);

            return $envelope('Something went wrong. Please try again later.', 500);
        });
    });

return $app->create();
