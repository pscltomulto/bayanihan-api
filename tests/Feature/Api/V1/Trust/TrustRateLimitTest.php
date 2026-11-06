<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 14 and Q20: ratings 20 an hour, dispute writes 20 an hour,
| reports 10 an hour and 30 a day, per user, and 100 an hour per address
| (fix round 1, raised from 30 in fix round 2); signed evidence links 60 a minute per dispute and address. Refused and replayed requests count; the
| next user keeps their own budget.
*/

beforeEach(fn () => R::boot(...R::ROUTES));

it('registers the ratings, disputes and reports limiters per user with the documented rates (:dataset)', function (string $name, array $expected) {
    $resolver = RateLimiter::limiter($name);
    expect($resolver)->not->toBeNull("Limiter {$name} is not registered");

    $request = Request::create('/');
    $request->setUserResolver(fn () => (new User)->forceFill(['id' => 41]));
    $other = Request::create('/');
    $other->setUserResolver(fn () => (new User)->forceFill(['id' => 42]));
    $limits = array_values((array) $resolver($request));
    $otherLimits = array_values((array) $resolver($other));

    expect(array_map(fn ($l) => [$l->maxAttempts, $l->decaySeconds], $limits))->toEqualCanonicalizing($expected);

    foreach ($limits as $i => $limit) {
        if ($limit->key === 'reports-ip:'.$request->ip()) {
            expect($otherLimits[$i]->key)->toBe($limit->key);

            continue;
        }

        expect($limit->key)->toContain('41')
            ->and($otherLimits[$i]->key)->not->toBe($limit->key);
    }
})->with([
    'ratings' => ['ratings', [[20, 3600]]],
    'disputes' => ['disputes', [[20, 3600]]],
    'reports' => ['reports', [[10, 3600], [30, 86400], [100, 3600]]],
]);

it('throttles each Phase 7 write route with its limiter (:dataset)', function (string $route, string $limiter) {
    $found = app('router')->getRoutes()->getByName("api.v1.{$route}");

    expect($found)->not->toBeNull()
        ->and($found->gatherMiddleware())->toContain("throttle:{$limiter}");
})->with([
    ['tasks.rating', 'ratings'],
    ['tasks.dispute', 'disputes'],
    ['disputes.statement', 'disputes'],
    ['disputes.evidence.store', 'disputes'],
    ['reports.store', 'reports'],
    ['disputes.evidence.show', 'dispute-photos'],
    ['tasks.cancel-request.store', 'task-work'],
    ['tasks.cancel-request.accept', 'task-work'],
    ['tasks.cancel-request.destroy', 'task-work'],
]);

it('allows 20 ratings per user per hour, then 429 with Retry-After, and another user keeps their budget', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    $statuses = [];

    foreach (range(1, 20) as $i) {
        $statuses[] = R::rate($poster, $task, 5)->getStatusCode();
    }

    expect($statuses)->toBe([201, ...array_fill(0, 19, 200)]);
    AuthFixtures::assertThrottled(R::rate($poster, $task, 5));
    R::rate($worker, $task, 4)->assertCreated();
});

it('counts refused ratings in the same budget', function () {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);

    foreach (range(1, 20) as $i) {
        R::rate($poster, $task, 9);
    }

    AuthFixtures::assertThrottled(R::rate($poster, $task, 5));
});

it('allows 20 dispute writes per user per hour across the dispute endpoints, then 429', function () {
    [$poster, $worker] = R::pair();
    $task = W::proofSubmitted($poster, $worker);
    $ulid = R::dispute($poster, $task)->assertCreated()->json('data.ulid');

    foreach (range(1, 10) as $i) {
        R::dispute($poster, $task)->assertOk();
    }

    foreach (range(1, 9) as $i) {
        R::statement($poster, $ulid, ['statement' => 'Isa pang pahayag para sa pagsubok.']);
    }

    AuthFixtures::assertThrottled(R::evidence($poster, $ulid, W::photos(1)));
    AuthFixtures::assertThrottled(R::dispute($poster, $task));
    R::statement($worker, $ulid, ['statement' => 'Ito po ang aking paliwanag sa nangyari.'])->assertOk();
});

it('allows 10 reports per user per hour, then 429, and another user keeps their budget', function () {
    $reporter = A::worker();
    $target = A::worker();
    $statuses = [];

    foreach (range(1, 10) as $i) {
        $statuses[] = R::report($reporter, 'user', $target->ulid, 'spam')->getStatusCode();
    }

    expect($statuses)->toBe([201, ...array_fill(0, 9, 200)]);
    AuthFixtures::assertThrottled(R::report($reporter, 'user', A::worker()->ulid, 'spam'));
    R::report(A::worker(), 'user', $target->ulid, 'spam')->assertCreated();
    expect(DB::table('reports')->count())->toBe(2);
});

it('allows 30 reports per user per day, then 429 even with hourly budget left', function () {
    $reporter = A::worker();
    $target = A::worker();

    foreach (range(1, 3) as $hour) {
        foreach (range(1, 10) as $i) {
            expect(R::report($reporter, 'user', $target->ulid, 'spam')->getStatusCode())->toBeIn([200, 201]);
        }

        $this->travel(61)->minutes();
    }

    AuthFixtures::assertThrottled(R::report($reporter, 'user', $target->ulid, 'spam'));
    $this->travel(21)->hours();
    expect(R::report($reporter, 'user', $target->ulid, 'spam')->getStatusCode())->toBe(200);
});

it('allows 100 reports per address per hour across users, then 429 for a fresh user from the same address', function () {
    $target = A::worker();

    foreach (range(1, 10) as $i) {
        $reporter = A::worker();

        foreach (range(1, 10) as $j) {
            expect(R::report($reporter, 'user', $target->ulid, 'spam')->getStatusCode())->toBeIn([200, 201]);
        }
    }

    AuthFixtures::assertThrottled(R::report(A::worker(), 'user', $target->ulid, 'spam'));
    expect(DB::table('reports')->count())->toBe(10);
});

it('counts refused reports in the same budget', function () {
    $reporter = A::worker();

    foreach (range(1, 10) as $i) {
        R::report($reporter, 'user', $reporter->ulid, 'spam');
    }

    AuthFixtures::assertThrottled(R::report($reporter, 'user', A::worker()->ulid, 'spam'));
});

it('allows 60 signed evidence requests per dispute and address per minute, then 429, and another dispute keeps its budget', function () {
    [$poster, $worker] = R::pair();
    $dispute = R::disputeRow(W::proofSubmitted($poster, $worker));
    R::evidenceRows($dispute, $poster, 1);
    [$p2, $w2] = R::pair();
    $other = R::disputeRow(W::proofSubmitted($p2, $w2));
    R::evidenceRows($other, $p2, 1);
    $url = R::showDispute($poster, $dispute)->json('data.evidence.poster.0.url');
    $otherUrl = R::showDispute($p2, $other)->json('data.evidence.poster.0.url');

    foreach (range(1, 60) as $i) {
        A::guest()->get($url)->assertOk();
    }

    AuthFixtures::assertThrottled(A::guest()->getJson($url));
    A::guest()->get($otherUrl)->assertOk();
});

it('keys the dispute-photos limiter by dispute ulid and address', function () {
    $resolver = RateLimiter::limiter('dispute-photos');
    expect($resolver)->not->toBeNull();

    $make = function (string $ulid, string $ip) use ($resolver) {
        $request = Request::create("/api/v1/disputes/{$ulid}/evidence/01JBG2A7K3M5N7P9Q1R3S5T7V9", 'GET', server: ['REMOTE_ADDR' => $ip]);
        $request->setRouteResolver(fn () => (new LaravelRoute('GET', 'api/v1/disputes/{dispute}/evidence/{evidence}', []))->bind($request));

        return $resolver($request);
    };
    $limit = $make('01JBG2A7K3M5N7P9Q1R3S5T7V9', '10.0.0.1');

    expect($limit->maxAttempts)->toBe(60)
        ->and($limit->decaySeconds)->toBe(60)
        ->and($limit->key)->not->toBe($make('01JBG2A7K3M5N7P9Q1R3S5T7VA', '10.0.0.1')->key)
        ->and($limit->key)->not->toBe($make('01JBG2A7K3M5N7P9Q1R3S5T7V9', '10.0.0.2')->key);
});
