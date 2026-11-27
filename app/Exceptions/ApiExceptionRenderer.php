<?php

namespace App\Exceptions;

use App\Exceptions\Domain\DomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders every exception on /api as {message, code, errors}.
 *
 * Laravel converts ModelNotFoundException and AuthorizationException into
 * HttpExceptions before render callbacks run, so they arrive here as such.
 * Only DomainException and ValidationException messages are passed through;
 * framework messages are never echoed to clients.
 */
class ApiExceptionRenderer
{
    private const CODES = [
        400 => 'BAD_REQUEST',
        401 => 'UNAUTHENTICATED',
        403 => 'FORBIDDEN',
        404 => 'NOT_FOUND',
        405 => 'METHOD_NOT_ALLOWED',
        409 => 'CONFLICT',
        413 => 'PAYLOAD_TOO_LARGE',
        415 => 'UNSUPPORTED_MEDIA_TYPE',
        419 => 'PAGE_EXPIRED',
        422 => 'UNPROCESSABLE_ENTITY',
        423 => 'LOCKED',
        429 => 'TOO_MANY_REQUESTS',
        503 => 'SERVICE_UNAVAILABLE',
    ];

    private const MESSAGES = [
        401 => 'Unauthenticated.',
        403 => 'This action is unauthorized.',
        404 => 'Resource not found.',
        405 => 'Method not allowed.',
        419 => 'Page expired.',
        423 => 'Locked.',
        429 => 'Too many requests.',
    ];

    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api', 'api/*')) {
            return null;
        }

        $headers = [];
        $errors = [];

        if ($e instanceof ValidationException) {
            [$status, $code, $message, $errors] = [$e->status, 'VALIDATION_FAILED', $e->getMessage(), $e->errors()];
        } elseif ($e instanceof AuthenticationException) {
            [$status, $code, $message] = [401, 'UNAUTHENTICATED', 'Unauthenticated.'];
        } elseif ($e instanceof DomainException) {
            [$status, $code, $message, $errors, $headers] = [$e->status(), $e->errorCode(), $e->getMessage(), $e->errors(), $e->headers()];
        } else {
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            if ($status >= 500) {
                $code = self::CODES[$status] ?? 'SERVER_ERROR';
                $fallback = $status === 503 ? 'Service unavailable.' : 'Server error.';
                $message = config('app.debug') && $e->getMessage() !== '' ? $e->getMessage() : $fallback;
            } else {
                $text = Response::$statusTexts[$status] ?? null;
                $code = self::CODES[$status] ?? ($text !== null ? trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper($text)), '_') : 'HTTP_ERROR');
                $message = self::MESSAGES[$status] ?? $text ?? 'Error';
            }
        }

        if ($status === 429) {
            // One number for the header and the body, so a script that can only read one of them gets the same wait.
            $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
            $headers['Retry-After'] = (string) $retryAfter;
            $errors = ['retry_after' => $retryAfter] + $errors;
        }

        return new JsonResponse([
            'message' => $message,
            'code' => $code,
            'errors' => $errors === [] ? new \stdClass : $errors,
        ], $status, $headers);
    }
}
