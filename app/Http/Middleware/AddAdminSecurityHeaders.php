<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Console-only security headers; no console response is cached, the page
 * showing a temporary password included. style-src keeps 'unsafe-inline' because
 * Inertia's progress bar injects a <style> element and Vue may insert static
 * markup with style attributes; scripts stay 'self' only. While the Vite dev
 * server runs (hot file), its origin and socket are allowed too. The "ops"
 * variant, used only on the Horizon and Pulse dashboards, also allows the
 * inline and evaluated scripts their bundled front ends need.
 */
class AddAdminSecurityHeaders
{
    public function __construct(private readonly Vite $vite) {}

    public function handle(Request $request, Closure $next, string $variant = 'console'): Response
    {
        $response = $next($request);

        $response->headers->set('Content-Security-Policy', $this->policy($variant === 'ops'));
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store, private');

        if (app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function policy(bool $ops): string
    {
        $dev = $this->devServer();
        $images = array_filter(["'self'", 'data:', 'blob:', $this->origin((string) config('filesystems.disks.public.url')), $dev]);

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => array_filter(["'self'", $ops ? "'unsafe-inline'" : null, $ops ? "'unsafe-eval'" : null, $dev]),
            'style-src' => array_filter(["'self'", "'unsafe-inline'", $dev]),
            'img-src' => array_values(array_unique($images)),
            'font-src' => array_filter(["'self'", 'data:', $dev]),
            'connect-src' => array_filter(["'self'", $dev, $dev === null ? null : preg_replace('/^http/', 'ws', $dev)]),
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'none'"],
        ];

        return implode('; ', array_map(fn (string $name, array $sources) => $name.' '.implode(' ', $sources), array_keys($directives), $directives));
    }

    private function devServer(): ?string
    {
        if (! $this->vite->isRunningHot()) {
            return null;
        }

        return $this->origin((string) file_get_contents($this->vite->hotFile()));
    }

    private function origin(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $host = str_contains($parts['host'], ':') && ! str_starts_with($parts['host'], '[') ? "[{$parts['host']}]" : $parts['host'];

        return $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
