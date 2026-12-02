<?php

namespace App\Http\Middleware;

use App\Exceptions\Domain\ConsentRequired;
use App\Models\User;
use App\Services\ConsentService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes need the current Terms and Privacy acceptance (decision 0012, Q6).
 * Runs after EnsureUserIsActive, so a suspended user is told about the
 * suspension first.
 */
class EnsureConsentCurrent
{
    public function __construct(private readonly ConsentService $consents) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $this->consents->needsTerms($user)) {
            throw new ConsentRequired;
        }

        return $next($request);
    }
}
