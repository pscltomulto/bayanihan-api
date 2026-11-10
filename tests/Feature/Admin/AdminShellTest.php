<?php

use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AdminFixtures as AF;

it('renders the admin login page with Inertia', function () {
    $this->get('/admin/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/Auth/Login'));
});

it('redirects a guest from the admin root to the login page', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
});

it('defines an admin session guard', function () {
    expect(config('auth.guards.admin.driver'))->toBe('session')
        ->and(config('auth.guards.admin.provider'))->toBe('admin_users');
});

it('backs the admin guard with the AdminUser model', function () {
    expect(config('auth.providers.admin_users.model'))->toBe(AdminUser::class);
});

it('keeps the admin guard provider separate from the app users provider', function () {
    expect(config('auth.guards.admin.provider'))->not->toBeNull()
        ->and(config('auth.guards.admin.provider'))->not->toBe(config('auth.guards.web.provider'))
        ->and(config('auth.providers.admin_users.model'))->not->toBe(config('auth.providers.users.model'));
});

function cspDirectives(string $header): array
{
    $directives = [];

    foreach (array_filter(array_map('trim', explode(';', $header))) as $directive) {
        $parts = preg_split('/\s+/', $directive);
        $directives[array_shift($parts)] = $parts;
    }

    return $directives;
}

it('sends the console security headers on signed-out and signed-in pages (:dataset)', function (string $page) {
    $response = match ($page) {
        'login' => AF::get(null, AF::LOGIN_URL),
        'dashboard' => AF::get(AF::staff('moderator'), '/admin'),
        'not found' => AF::get(AF::staff('moderator'), '/admin/disputes/01JBF6Q2M8R4T6V8X0Z2B4D6F8'),
    };

    $csp = cspDirectives((string) $response->headers->get('Content-Security-Policy'));
    expect($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Referrer-Policy'))->toBe('same-origin')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($csp['frame-ancestors'] ?? null)->toBe(["'none'"])
        ->and($csp['object-src'] ?? null)->toBe(["'none'"])
        ->and($csp['base-uri'] ?? null)->toBe(["'self'"])
        ->and($csp['script-src'] ?? [])->toContain("'self'")->not->toContain("'unsafe-inline'")->not->toContain("'unsafe-eval'")
        ->and($csp['img-src'] ?? [])->toContain("'self'")->toContain('data:');
})->with(['login', 'dashboard', 'not found']);

it('lets the Vite dev server load scripts, styles and its socket while it runs', function () {
    $hot = storage_path('framework/testing-vite.hot');
    file_put_contents($hot, 'http://localhost:5173');
    $this->withVite();
    Vite::useHotFile($hot);

    try {
        $csp = cspDirectives((string) AF::get(null, AF::LOGIN_URL)->headers->get('Content-Security-Policy'));
    } finally {
        unlink($hot);
    }

    expect($csp['script-src'])->toContain('http://localhost:5173')
        ->and($csp['style-src'])->toContain('http://localhost:5173')
        ->and($csp['connect-src'])->toContain('http://localhost:5173')->toContain('ws://localhost:5173');
});

it('keeps the console headers off the app API', function () {
    $response = $this->getJson('/api/v1/health');

    expect($response->headers->get('Content-Security-Policy'))->toBeNull()
        ->and($response->headers->get('X-Frame-Options'))->toBeNull();
});

it('shares the display timezone from config with every console page', function () {
    config(['app.display_timezone' => 'Asia/Tokyo']);

    $this->get('/admin/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('timezone', 'Asia/Tokyo'));
});

it('sends HSTS on console pages in production only, and never on the app API', function () {
    expect(AF::get(null, AF::LOGIN_URL)->headers->get('Strict-Transport-Security'))->toBeNull();

    $this->app['env'] = 'production';

    try {
        expect(AF::get(null, AF::LOGIN_URL)->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000; includeSubDomains')
            ->and(AF::get(AF::staff('moderator'), '/admin')->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000; includeSubDomains')
            ->and($this->getJson('/api/v1/health')->headers->get('Strict-Transport-Security'))->toBeNull();
    } finally {
        // TrustHosts sets Symfony's static trusted hosts outside the testing env; later tests in this process must not inherit them.
        Request::setTrustedHosts([]);
    }
});
