<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Testing\TestResponse;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * A browser on the PWA's origin (run I1): it keeps the cookies the API sets and
 * sends them back on the next request, sends the Origin header on every request
 * and the X-CSRF-TOKEN header on every write once it holds a token.
 *
 * The Laravel test client neither keeps response cookies nor sends cookies on a
 * JSON request unless asked, so this jar stands in for the browser's. The jar is
 * handed to the test client for one request only and cleared afterwards, so a
 * token-client call made later in the same test never carries a browser cookie.
 * Guards are forgotten before every request, as a fresh PHP process would.
 */
final class Browser
{
    public const APP_ORIGIN = 'http://app.bayanihan.test';

    public const VITE_ORIGIN = 'http://localhost:5173';

    public const APP_COOKIE = 'bayanihan_app_session';

    public const CSRF_URL = '/api/v1/auth/csrf';

    public const CODE = '123456';

    /** @var array<string, array{value: string, encrypted: bool}> */
    private array $jar = [];

    public ?string $csrfToken = null;

    public function __construct(public ?string $origin = self::APP_ORIGIN) {}

    /**
     * Browser tests keep sessions in the database, the way production keeps them
     * in Redis: outside the PHP process. The array driver would keep them in the
     * handler object and lose them whenever the session store is rebuilt.
     */
    public static function useDatabaseSessions(): void
    {
        config(['session.driver' => 'database']);
        app('session')->forgetDrivers();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public function json(string $method, string $uri, array $data = [], array $headers = [], bool $withCsrf = true): TestResponse
    {
        return $this->send($method, $uri, $data, $headers, $withCsrf, json: true);
    }

    /**
     * A plain form request (the admin console's sign-in form).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public function form(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->send($method, $uri, $data, $headers, withCsrf: false, json: false);
    }

    public function get(string $uri, array $headers = []): TestResponse
    {
        return $this->json('GET', $uri, [], $headers);
    }

    public function csrf(): TestResponse
    {
        $response = $this->get(self::CSRF_URL);
        $token = $response->json('data.csrf_token');
        $this->csrfToken = is_string($token) ? $token : null;

        return $response;
    }

    /**
     * Sign the phone in the way the PWA does: fetch a CSRF token, then verify a
     * code. The code is stored directly so repeated sign-ins of one phone are not
     * held up by the request cooldown; the OTP request itself is covered in
     * BrowserSignInTest.
     *
     * @param  array<string, mixed>  $extra
     */
    public function signIn(User|string $phone, array $extra = []): TestResponse
    {
        $phone = $phone instanceof User ? $phone->phone : $phone;

        if ($this->csrfToken === null) {
            $this->csrf();
        }

        AuthFixtures::issueCode($phone, self::CODE);

        $response = $this->json('POST', AuthFixtures::OTP_VERIFY, ['phone' => $phone, 'code' => self::CODE] + $extra);
        $token = $response->json('data.csrf_token');

        if (is_string($token)) {
            $this->csrfToken = $token;
        }

        return $response;
    }

    /**
     * Drop the CSRF token, as a page script that never fetched one would send none.
     */
    public function withoutCsrfToken(): self
    {
        $this->csrfToken = null;

        return $this;
    }

    public function cookie(string $name): ?string
    {
        return $this->jar[$name]['value'] ?? null;
    }

    public function sessionId(): ?string
    {
        return $this->cookie(self::APP_COOKIE);
    }

    /**
     * @return list<string>
     */
    public function cookieNames(): array
    {
        return array_keys($this->jar);
    }

    /**
     * A second browser holding a copy of this one's cookies and token as they are now.
     */
    public function copy(): self
    {
        return clone $this;
    }

    /**
     * Take the cookies a response set into the jar (a response made outside this browser).
     */
    public function adopt(TestResponse $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $expires = $cookie->getExpiresTime();

            if ($expires !== 0 && $expires < now()->getTimestamp()) {
                unset($this->jar[$cookie->getName()]);

                continue;
            }

            $this->jar[$cookie->getName()] = self::read($cookie);
        }
    }

    /**
     * The raw Set-Cookie for the name on the response, or null when it set none.
     */
    public static function setCookie(TestResponse $response, string $name): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function setCookieNames(TestResponse $response): array
    {
        return array_values(array_map(fn (Cookie $cookie) => $cookie->getName(), $response->headers->getCookies()));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $uri, array $data, array $headers, bool $withCsrf, bool $json): TestResponse
    {
        app('auth')->forgetGuards();
        // withoutToken() answers the TestCase itself; test() is only Pest's proxy to it.
        $test = test()->withoutToken();

        if ($this->origin !== null) {
            $headers += ['Origin' => $this->origin];
        }

        if ($withCsrf && $this->csrfToken !== null && ! in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $headers += ['X-CSRF-TOKEN' => $this->csrfToken];
        }

        $encrypted = array_map(fn (array $c) => $c['value'], array_filter($this->jar, fn (array $c) => $c['encrypted']));
        $plain = array_map(fn (array $c) => $c['value'], array_filter($this->jar, fn (array $c) => ! $c['encrypted']));

        self::setClientState($test, $encrypted, $plain, true);

        try {
            $response = match (true) {
                $json => $test->json($method, $uri, $data, $headers),
                strtoupper($method) === 'GET' => $test->get($uri, $headers),
                default => $test->post($uri, $data, $headers),
            };
        } finally {
            self::setClientState($test, [], [], false);
        }

        $this->adopt($response);

        return $response;
    }

    /**
     * The test client keeps these in protected properties with no public way to clear them.
     *
     * @param  array<string, string>  $encrypted
     * @param  array<string, string>  $plain
     */
    private static function setClientState(object $test, array $encrypted, array $plain, bool $withCredentials): void
    {
        (new ReflectionProperty($test, 'defaultCookies'))->setValue($test, $encrypted);
        (new ReflectionProperty($test, 'unencryptedCookies'))->setValue($test, $plain);
        (new ReflectionProperty($test, 'withCredentials'))->setValue($test, $withCredentials);
    }

    /**
     * @return array{value: string, encrypted: bool}
     */
    private static function read(Cookie $cookie): array
    {
        try {
            $value = CookieValuePrefix::remove(app('encrypter')->decrypt((string) $cookie->getValue(), false));

            return ['value' => $value, 'encrypted' => true];
        } catch (DecryptException) {
            return ['value' => (string) $cookie->getValue(), 'encrypted' => false];
        }
    }
}
