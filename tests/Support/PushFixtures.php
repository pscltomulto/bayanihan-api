<?php

namespace Tests\Support;

use App\Services\Push\PushSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Test-only FCM HTTP v1 setup: a throwaway RSA service account written to a
 * temporary file, the fcm push driver, and canned responses of the Google
 * OAuth and FCM endpoints.
 */
final class PushFixtures
{
    public const PROJECT = 'bayanihan-test';

    public const CLIENT_EMAIL = 'push@bayanihan-test.iam.gserviceaccount.com';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const SEND_URL = 'https://fcm.googleapis.com/v1/projects/bayanihan-test/messages:send';

    public const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public const ACCESS_TOKEN = 'ya29.test-access-token';

    private static string $publicKey = '';

    /**
     * Generate a key pair, write the service account JSON and switch the driver to fcm.
     */
    public static function configure(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privatePem);
        self::$publicKey = (string) openssl_pkey_get_details($key)['key'];

        $path = storage_path('framework/testing/fcm-'.bin2hex(random_bytes(6)).'.json');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode([
            'type' => 'service_account',
            'project_id' => self::PROJECT,
            'private_key_id' => 'test-key-id',
            'private_key' => $privatePem,
            'client_email' => self::CLIENT_EMAIL,
            'token_uri' => self::TOKEN_URL,
        ]));
        test()->beforeApplicationDestroyed(fn () => @unlink($path));

        config([
            'bayanihan.push.driver' => 'fcm',
            'bayanihan.push.fcm.project_id' => self::PROJECT,
            'bayanihan.push.fcm.credentials' => $path,
        ]);
        app()->forgetInstance(PushSender::class);
    }

    public static function publicKey(): string
    {
        return self::$publicKey;
    }

    /**
     * Fake the OAuth endpoint (expires_in 3600) and the FCM endpoint with the given send responses, in order.
     *
     * @param  list<mixed>  $sends
     */
    public static function fake(array $sends = []): void
    {
        $sequence = Http::sequence();

        foreach ($sends as $response) {
            $sequence->pushResponse($response);
        }

        $sequence->whenEmpty(Http::response(['name' => 'projects/'.self::PROJECT.'/messages/0:1']));

        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => self::ACCESS_TOKEN, 'expires_in' => 3600, 'token_type' => 'Bearer']),
            'fcm.googleapis.com/*' => $sequence,
        ]);
    }

    public static function unregistered(): mixed
    {
        return Http::response(['error' => [
            'code' => 404, 'message' => 'Requested entity was not found.', 'status' => 'NOT_FOUND',
            'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
        ]], 404);
    }

    public static function invalidToken(): mixed
    {
        return Http::response(['error' => [
            'code' => 400, 'message' => 'The registration token is not a valid FCM registration token', 'status' => 'INVALID_ARGUMENT',
            'details' => [
                ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'INVALID_ARGUMENT'],
                ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'message.token', 'description' => 'Invalid registration token']]],
            ],
        ]], 400);
    }

    /**
     * A 400 about the payload, not the token.
     */
    public static function badPayload(): mixed
    {
        return Http::response(['error' => [
            'code' => 400, 'message' => "Invalid value at 'message.android.ttl' (type.googleapis.com/google.protobuf.Duration), \"abc\"", 'status' => 'INVALID_ARGUMENT',
            'details' => [['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'message.android.ttl', 'description' => 'Invalid duration']]]],
        ]], 400);
    }

    public static function serverError(int $status = 500): mixed
    {
        return Http::response(['error' => ['code' => $status, 'message' => 'Internal error', 'status' => $status === 429 ? 'RESOURCE_EXHAUSTED' : 'INTERNAL']], $status);
    }

    /**
     * @return list<Request>
     */
    public static function sends(): array
    {
        return Http::recorded(fn (Request $request) => str_starts_with($request->url(), 'https://fcm.googleapis.com/'))
            ->map(fn (array $pair) => $pair[0])->values()->all();
    }

    /**
     * @return list<Request>
     */
    public static function tokenCalls(): array
    {
        return Http::recorded(fn (Request $request) => str_starts_with($request->url(), self::TOKEN_URL))
            ->map(fn (array $pair) => $pair[0])->values()->all();
    }

    /**
     * Decode and verify an RS256 JWT with the generated public key.
     *
     * @return array{header: array<string, mixed>, claims: array<string, mixed>, valid: bool}
     */
    public static function jwt(string $jwt): array
    {
        [$header, $claims, $signature] = explode('.', $jwt);
        $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/').str_repeat('=', (4 - strlen($part) % 4) % 4));

        return [
            'header' => json_decode((string) $decode($header), true),
            'claims' => json_decode((string) $decode($claims), true),
            'valid' => openssl_verify("{$header}.{$claims}", (string) $decode($signature), self::$publicKey, OPENSSL_ALGO_SHA256) === 1,
        ];
    }
}
