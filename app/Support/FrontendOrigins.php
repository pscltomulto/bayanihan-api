<?php

namespace App\Support;

/**
 * FRONTEND_URLS (comma-separated origins) is the one list every origin check
 * derives from: CORS, Sanctum's stateful hosts and Reverb's allowed origins.
 * Config files call these at load time with env() values; the class itself
 * reads no environment, so a cached config keeps working.
 */
final class FrontendOrigins
{
    private const LOCAL_DEFAULT = 'http://app.bayanihan.test,http://localhost:5173';

    /**
     * FRONTEND_URLS, or the local origins when unset on local and testing.
     * Anywhere else an unset value means no frontend at all.
     *
     * @return list<string>
     */
    public static function resolve(?string $frontendUrls, ?string $appEnv): array
    {
        return self::parse($frontendUrls ?? (in_array($appEnv, ['local', 'testing'], true) ? self::LOCAL_DEFAULT : ''));
    }

    /**
     * @return list<string>
     */
    public static function parse(?string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn (string $url) => $url !== ''));
    }

    /**
     * host[:port] of each origin, as Sanctum matches Origin and Referer.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    public static function statefulHosts(array $urls): array
    {
        return array_values(array_unique(array_filter(array_map(function (string $url): ?string {
            $host = parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT);

            return is_string($host) ? $host.($port !== null ? ':'.$port : '') : null;
        }, $urls))));
    }

    /**
     * The bare host of each origin, as Reverb matches a socket's Origin.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    public static function hosts(array $urls): array
    {
        return array_values(array_unique(array_filter(array_map(fn (string $url) => parse_url($url, PHP_URL_HOST) ?: null, $urls))));
    }
}
