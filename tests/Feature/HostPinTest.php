<?php

use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PushFixtures;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Fix round 1 (Symfony host advisories): the app trusts only APP_URL's host,
| and signed URLs are built on APP_URL whatever Host header the request had.
*/

beforeEach(fn () => R::boot('disputes.show'));

// TrustHosts sets Symfony's static trusted hosts outside the testing env; later tests in this process must not inherit them.
afterEach(fn () => Request::setTrustedHosts([]));

it('trusts exactly the APP_URL host, without subdomains', function () {
    expect(app(Kernel::class)->hasMiddleware(TrustHosts::class))->toBeTrue();

    $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    $patterns = app(TrustHosts::class)->hosts();

    expect($patterns)->toBe(['^'.preg_quote($host).'$'])
        ->and(preg_match('{'.$patterns[0].'}i', $host))->toBe(1)
        ->and(preg_match('{'.$patterns[0].'}i', 'evil.example'))->toBe(0)
        ->and(preg_match('{'.$patterns[0].'}i', 'api.'.$host))->toBe(0);
});

it('builds signed evidence links on APP_URL even when the request names another host', function () {
    [$poster, $worker] = R::pair();
    $dispute = R::disputeRow(W::proofSubmitted($poster, $worker));
    R::evidenceRows($dispute, $poster, 1);
    $root = rtrim((string) config('app.url'), '/');

    $url = A::call($poster, 'GET', 'http://evil.example/api/v1/disputes/'.$dispute->ulid)->assertOk()->json('data.evidence.poster.0.url');

    expect($url)->toStartWith($root.'/')
        ->and($url)->not->toContain('evil.example');
    $this->get($url)->assertOk();
});

it('builds https signed evidence links in production that still verify', function () {
    [$poster, $worker] = R::pair();
    $dispute = R::disputeRow(W::proofSubmitted($poster, $worker));
    R::evidenceRows($dispute, $poster, 1);
    PushFixtures::configure();
    $this->app['env'] = 'production';
    config(['app.debug' => false, 'bayanihan.trusted_proxies' => ['10.0.0.0/8'], 'app.url' => 'https://api.example.ph', 'bayanihan.frontend_urls' => ['https://app.example.ph'], 'reverb.apps.apps.0.allowed_origins' => ['app.example.ph'], 'session.secure' => true, 'session.driver' => 'redis', 'session.app_cookie' => '__Host-bayanihan_app_session']);
    (new AppServiceProvider($this->app))->boot();
    $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

    $url = A::call($poster, 'GET', '/api/v1/disputes/'.$dispute->ulid)->assertOk()->json('data.evidence.poster.0.url');

    expect($url)->toStartWith('https://'.$host)
        ->and($this->app->isProduction())->toBeTrue();
    $this->get($url)->assertOk();
});

it('keeps the APP_URL scheme outside production', function () {
    [$poster, $worker] = R::pair();
    $dispute = R::disputeRow(W::proofSubmitted($poster, $worker));
    R::evidenceRows($dispute, $poster, 1);
    $root = rtrim((string) config('app.url'), '/');

    $url = A::call($poster, 'GET', '/api/v1/disputes/'.$dispute->ulid)->assertOk()->json('data.evidence.poster.0.url');

    expect($root)->toStartWith('http://')
        ->and($url)->toStartWith($root.'/');
});
