<?php

namespace App\Exceptions;

use App\Exceptions\Domain\DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        $headers = [];
        $errors = [];

        if ($e instanceof ValidationException) {
            [$status, $code, $message, $errors] = [422, 'VALIDATION_FAILED', $e->getMessage(), $e->errors()];
        } elseif ($e instanceof AuthenticationException) {
            [$status, $code, $message] = [401, 'UNAUTHENTICATED', 'Unauthenticated.'];
        } elseif ($e instanceof AuthorizationException) {
            [$status, $code, $message] = [403, 'FORBIDDEN', $e->getMessage() ?: 'Forbidden.'];
        } elseif ($e instanceof ModelNotFoundException) {
            [$status, $code, $message] = [404, 'NOT_FOUND', 'Resource not found.'];
        } elseif ($e instanceof DomainException) {
            [$status, $code, $message] = [$e->status(), $e->errorCode(), $e->getMessage()];
        } elseif ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $headers = $e->getHeaders();
            $code = match ($status) {
                400 => 'BAD_REQUEST',
                401 => 'UNAUTHENTICATED',
                403 => 'FORBIDDEN',
                404 => 'NOT_FOUND',
                405 => 'METHOD_NOT_ALLOWED',
                409 => 'CONFLICT',
                419 => 'PAGE_EXPIRED',
                429 => 'TOO_MANY_REQUESTS',
                503 => 'SERVICE_UNAVAILABLE',
                default => $status >= 500 ? 'SERVER_ERROR' : 'HTTP_ERROR',
            };
            $message = $e->getMessage() !== '' ? $e->getMessage() : (Response::$statusTexts[$status] ?? 'Error');
        } else {
            $status = 500;
            $code = 'SERVER_ERROR';
            $message = config('app.debug') ? ($e->getMessage() ?: 'Server error.') : 'Server error.';
        }

        return new JsonResponse([
            'message' => $message,
            'code' => $code,
            'errors' => $errors === [] ? new \stdClass : $errors,
        ], $status, $headers);
    }
}
