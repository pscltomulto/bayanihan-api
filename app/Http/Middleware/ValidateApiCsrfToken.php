<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * CSRF for the PWA's cookie session. The token travels in the body of GET
 * /api/v1/auth/csrf, so no XSRF-TOKEN cookie is written (it would clash with
 * the console's on the same host). The app is always another origin, so a
 * Sec-Fetch-Site header never stands in for the token, and the check runs in
 * tests too, where the framework would skip it.
 */
class ValidateApiCsrfToken extends PreventRequestForgery
{
    protected $addHttpCookie = false;

    protected function hasValidOrigin($request)
    {
        return false;
    }

    protected function runningUnitTests()
    {
        return false;
    }
}
