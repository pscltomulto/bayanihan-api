<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * An OAuth access token for the FCM HTTP v1 API, from a service-account JWT
 * (RS256, signed with openssl_sign) exchanged at Google's token endpoint and
 * cached until 5 minutes before it expires.
 */
class FcmAccessToken
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const EXPIRY_MARGIN_SECONDS = 300;

    public function __construct(private readonly string $credentialsPath) {}

    public function get(): string
    {
        $account = $this->account();
        $cacheKey = $this->cacheKey($account);
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()->connectTimeout(5)->timeout(10)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $this->jwt($account),
        ])->throw();

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('The FCM token endpoint returned no access token.');
        }

        $ttl = (int) $response->json('expires_in', 3600) - self::EXPIRY_MARGIN_SECONDS;

        if ($ttl > 0) {
            Cache::put($cacheKey, $token, $ttl);
        }

        return $token;
    }

    public function forget(): void
    {
        Cache::forget($this->cacheKey($this->account()));
    }

    /**
     * @param  array{client_email: string, private_key: string}  $account
     */
    private function cacheKey(array $account): string
    {
        return 'push:fcm:access-token:'.sha1($account['client_email']);
    }

    /**
     * @param  array{client_email: string, private_key: string}  $account
     */
    private function jwt(array $account): string
    {
        $now = now()->getTimestamp();
        $header = $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64Url((string) json_encode([
            'iss' => $account['client_email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        if (! openssl_sign("{$header}.{$claims}", $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the FCM service-account JWT.');
        }

        return "{$header}.{$claims}.".$this->base64Url($signature);
    }

    /**
     * @return array{client_email: string, private_key: string}
     */
    private function account(): array
    {
        $json = is_readable($this->credentialsPath) ? file_get_contents($this->credentialsPath) : false;
        $account = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($account) || ! is_string($account['client_email'] ?? null) || ! is_string($account['private_key'] ?? null)) {
            throw new RuntimeException('The FCM service-account credentials file is missing or invalid.');
        }

        return ['client_email' => $account['client_email'], 'private_key' => $account['private_key']];
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
