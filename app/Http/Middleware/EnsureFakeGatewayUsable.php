<?php

namespace App\Http\Middleware;

use App\Enums\PaymentProvider;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checked per request, not when routes are loaded, so a route cache built
 * in another environment can never open the fake checkout in production.
 */
class EnsureFakeGatewayUsable
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PaymentProvider::Fake->isUsable(), 404);

        return $next($request);
    }
}
