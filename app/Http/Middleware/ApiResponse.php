<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApiResponse
{
    /**
     * Wrap JSON API responses in the established envelope while preserving
     * the real HTTP status code (#24). Non-JSON / binary / streamed
     * responses (downloads, PDFs) pass through untouched.
     *
     * Envelope (backward compatible with the previous shape):
     *   { success, message, data, isError, error, status_code }
     * where `data` is the controller's original JSON body, exactly as
     * before, so existing frontend parsing (data.data / data.token ...)
     * keeps working. `success`/`message` mirror the inner body when present.
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if ($request->isMethod('OPTIONS')
            || $response instanceof BinaryFileResponse
            || $response instanceof StreamedResponse
            || !$response instanceof Response) {
            return $response;
        }

        $contentType = (string) $response->headers->get('Content-Type', '');
        if (!str_contains($contentType, 'json')) {
            return $response;
        }

        $decoded = json_decode($response->getContent(), true);
        if (!is_array($decoded)) {
            return $response;
        }

        if (array_key_exists('isError', $decoded) && array_key_exists('status_code', $decoded)) {
            return $response;
        }

        $status = $response->status();
        $isError = $status >= 400;

        $message = $decoded['message'] ?? $decoded['error'] ?? null;
        if (is_array($message)) {
            $message = null;
        }
        if ($message === null && isset($decoded['errors']) && is_array($decoded['errors'])) {
            $first = collect($decoded['errors'])->flatten()->first();
            $message = is_string($first) ? $first : null;
        }

        $formatted = [
            'success' => $decoded['success'] ?? !$isError,
            'message' => $message ?? ($isError ? (Response::$statusTexts[$status] ?? 'An error occurred') : 'Success'),
            'data' => $decoded,
            'isError' => $isError,
            'error' => $isError ? [
                'code' => $status,
                'message' => Response::$statusTexts[$status] ?? 'Unknown error',
                'errMsg' => $message ?? 'An error occurred',
                'errors' => $decoded['errors'] ?? null,
            ] : null,
            'status_code' => $status,
        ];

        $json = response()->json($formatted, $status);

        foreach ($response->headers->all() as $key => $values) {
            if (in_array(strtolower($key), ['content-type', 'content-length'], true)) {
                continue;
            }
            foreach ($values as $value) {
                $json->headers->set($key, $value, false);
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $json->headers->setCookie($cookie);
        }

        return $json;
    }
}
