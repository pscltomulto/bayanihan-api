<?php

namespace App\Support;

/**
 * FRONTEND_URLS (comma-separated origins) is the one list every origin check
 * derives from: CORS, Sanctum's stateful hosts and Reverb's allowed origins.
 * Config files call these at load time, so they read only their argument.
 */
final class FrontendOrigins
{
    public const LOCAL_DEFAULT = 'http://app.bayanihan.test,http://localhost:5173';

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
