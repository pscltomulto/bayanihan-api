<?php

use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Phase 10 plan task 7 (Q8): the console gets a backstop of 300 requests a
| minute per staff member on every admin.* route. The ops pages keep their
| own ops-pages budget (120 a minute) so Horizon and Pulse polling never eats
| the console's budget, and the console's never blocks the dashboards.
|
| Contract:
| - admin-requests: Limit::perMinute(300), keyed by the admin guard's staff
|   id (by IP for a guest on the sign-in page).
| - The 301st console request in a minute answers the Admin/Error page with
|   status 429, code TOO_MANY_REQUESTS and a Retry-After header.
*/

beforeEach(fn () => R::boot());

function backstopExhaust(AdminUser $staff): array
{
    $statuses = [];

    foreach (range(1, 300) as $i) {
        $statuses[] = AF::get($i === 1 ? $staff : null, '/admin')->getStatusCode();
    }

    return $statuses;
}

it('registers admin-requests at 300 a minute keyed per staff member', function () {
    $resolver = RateLimiter::limiter('admin-requests');
    expect($resolver)->not->toBeNull('Limiter admin-requests is not registered');

    $a = Request::create('/admin');
    $a->setUserResolver(fn ($guard = null) => (new AdminUser)->forceFill(['id' => 41]));
    $b = Request::create('/admin');
    $b->setUserResolver(fn ($guard = null) => (new AdminUser)->forceFill(['id' => 42]));
    $limitA = array_values(is_array($r = $resolver($a)) ? $r : [$r])[0];
    $limitB = array_values(is_array($r = $resolver($b)) ? $r : [$r])[0];

    expect([$limitA->maxAttempts, $limitA->decaySeconds])->toBe([300, 60])
        ->and($limitA->key)->toContain('41')
        ->and($limitB->key)->not->toBe($limitA->key);
});

it('lets a staff member make 300 console requests a minute, then answers 429 with Retry-After', function () {
    $staff = AF::staff('moderator');

    expect(backstopExhaust($staff))->toBe(array_fill(0, 300, 200));

    $response = AF::get(null, '/admin');
    $response->assertStatus(429);
    expect(AF::component($response))->toBe('Admin/Error')
        ->and(AF::props($response)['code'] ?? null)->toBe('TOO_MANY_REQUESTS')
        ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('keeps a separate console budget for another staff member', function () {
    backstopExhaust(AF::staff('admin'));

    AF::get(AF::staff('admin'), '/admin')->assertOk();
});

it('still opens the ops pages for a staff member whose console budget is spent', function () {
    $staff = AF::staff('admin');
    backstopExhaust($staff);
    AF::get(null, '/admin')->assertStatus(429);

    AF::get(null, '/horizon')->assertOk();
    AF::get(null, '/pulse')->assertOk();
});

it('lets ops-pages polling run 120 a minute without spending the console budget, then 429 on the ops pages only', function () {
    $staff = AF::staff('admin');
    $statuses = [];

    foreach (range(1, 120) as $i) {
        $statuses[] = AF::get($i === 1 ? $staff : null, '/horizon/api/stats')->getStatusCode();
    }

    expect($statuses)->toBe(array_fill(0, 120, 200));
    AF::get(null, '/horizon/api/stats')->assertStatus(429);
    AF::get(null, '/admin')->assertOk();
});
