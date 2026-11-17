<?php

namespace App\Exceptions;

use App\Exceptions\Domain\AdminSelfAction;
use App\Exceptions\Domain\DomainException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The console never answers JSON (decision 0008). A domain refusal goes back
 * to the page with flash.error = {code, message, errors when it has any} (ACCOUNT_CLOSED included,
 * though the API answers it 403); ADMIN_SELF_ACTION and the listed HTTP
 * errors render the Admin/Error page.
 * Validation, sign-in redirects and server errors keep Laravel's handling.
 */
class AdminExceptionRenderer
{
    private const PAGES = [
        403 => ['FORBIDDEN', 'You do not have access to this.'],
        404 => ['NOT_FOUND', 'This page does not exist.'],
        410 => ['GONE', 'This is no longer available.'],
        429 => ['TOO_MANY_REQUESTS', 'Too many attempts. Wait a minute and try again.'],
    ];

    public function __invoke(Throwable $e, Request $request): ?Response
    {
        if (! $request->is('admin', 'admin/*')) {
            return null;
        }

        if ($e instanceof DomainException) {
            if ($e instanceof AdminSelfAction) {
                return $this->errorPage($request, 403, $e->errorCode(), $e->getMessage());
            }

            return redirect()->back()->with('flash.error', ['code' => $e->errorCode(), 'message' => $e->getMessage()] + ($e->errors() === [] ? [] : ['errors' => $e->errors()]));
        }

        if ($e instanceof HttpExceptionInterface && isset(self::PAGES[$e->getStatusCode()])) {
            $status = $e->getStatusCode();
            [$code, $message] = self::PAGES[$status];

            return $this->errorPage($request, $status, $code, $status === 410 && $e->getMessage() !== '' ? $e->getMessage() : $message, $e->getHeaders());
        }

        return null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function errorPage(Request $request, int $status, string $code, string $message, array $headers = []): Response
    {
        Inertia::setRootView('admin');

        $response = Inertia::render('Admin/Error', ['status' => $status, 'code' => $code, 'message' => $message])
            ->toResponse($request)
            ->setStatusCode($status);
        $response->headers->add($headers);

        return $response;
    }
}
