<?php

use App\Http\Middleware\AddAdminSecurityHeaders;
use Illuminate\Support\Facades\File;
use Knuckles\Camel\Camel;
use Knuckles\Scribe\ScribeServiceProvider;
use Knuckles\Scribe\Writing\HtmlWriter;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (10b), K3/T1: /docs runs on the console origin next to a staff
| session, so it carries the console security headers and loads no script,
| stylesheet or font from another host. The page Scribe renders is built
| here from the committed .scribe/ sources with the app's theme view, into a
| temporary folder, and scanned.
*/

beforeEach(function () {
    R::boot();
    app('view')->getFinder()->prependLocation(base_path('tests/Support/views'));
});

function docsRenderedPage(): string
{
    // Scribe loads its translations once per process behind a static flag; each test has a fresh app.
    ScribeServiceProvider::$customTranslationLayerLoaded = false;
    $groups = Camel::prepareGroupedEndpointsForOutput(Camel::loadEndpointsIntoGroups(base_path('.scribe/endpoints')));
    $folder = sys_get_temp_dir().'/bayanihan-docs-'.bin2hex(random_bytes(6));

    try {
        app(HtmlWriter::class)->generate($groups, base_path('.scribe'), $folder);

        return (string) file_get_contents("{$folder}/index.html");
    } finally {
        File::deleteDirectory($folder);
    }
}

it('puts the console security headers on the :dataset route', function (string $name) {
    $route = app('router')->getRoutes()->getByName($name);

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain(AddAdminSecurityHeaders::class);
})->with(['scribe', 'scribe.postman', 'scribe.openapi']);

it('sends the console security headers with the docs page', function () {
    $response = AF::get(AF::staff('moderator'), '/docs')->assertOk();
    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)->toContain("frame-ancestors 'none'")
        ->and(preg_match('/script-src ([^;]*)/', $csp, $m))->toBe(1)
        ->and($m[1])->toContain("'self'")->not->toContain('unsafe-inline')->not->toContain('unsafe-eval')->not->toContain('http')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('sends the console security headers with a guest redirect from :dataset', function (string $uri) {
    $response = $this->get($uri);

    expect($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and((string) $response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
})->with(['/docs', '/docs.openapi', '/docs.postman']);

it('renders a docs page that loads nothing from another host', function () {
    $html = docsRenderedPage();

    preg_match_all('/<(?:script|link|img)\b[^>]*\b(?:src|href)\s*=\s*["\']?((?:https?:)?\/\/[^"\'\s>]+)/i', $html, $m);

    expect($html)->toContain('<body')
        ->and($m[1])->toBe([]);
});

it('renders a docs page with no inline script, which the console CSP would block', function () {
    $html = docsRenderedPage();

    preg_match_all('/<script\b(?![^>]*\bsrc=)[^>]*>/i', $html, $m);

    expect($m[0])->toBe([]);
});

it('ships every script the rendered docs page loads from public/', function () {
    $html = docsRenderedPage();

    preg_match_all('/<script\b[^>]*\bsrc="\/([^"?]+)/i', $html, $m);

    expect($m[1])->not->toBe([]);

    foreach ($m[1] as $path) {
        expect(is_file(public_path($path)))->toBeTrue("public/{$path} is missing");
    }
});

it('overrides the stock Scribe theme view it was copied from', function () {
    expect(sha1_file(base_path('vendor/knuckleswtf/scribe/resources/views/themes/default/index.blade.php')))
        ->toBe('c9b316ef4d00a9067fa9560acbe7236fc7a6a11d', 'Scribe changed its default theme view: re-copy it into resources/views/vendor/scribe/themes/default/index.blade.php, drop the CDN tags again, check public/scribe-local/theme-shims.js still covers what theme-default.js calls, then update this hash.');
});
