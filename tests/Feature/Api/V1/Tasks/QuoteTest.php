<?php

use App\Enums\UserStatus;
use App\Models\LedgerEntry;
use App\Models\Setting;
use App\Models\Task;
use App\Support\Settings;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => T::bootApi('tasks.quote'));

it('quotes the fee the server will charge, the worker share, the balance and the tier maximum', function (int $points) {
    $user = T::poster(777, tier: 2);

    $response = T::get($user, '/api/v1/tasks/quote', ['points' => $points])->assertOk();

    $fee = W::fees()->taskFee($points);
    expect($response->json('data'))->toBe([
        'points' => $points,
        'fee' => $fee,
        'worker_receives' => $points - $fee,
        'available' => 777,
        'max_points' => 5000,
    ]);
})->with([50, 150, 300, 1000, 5000]);

it('quotes the expected fee table: 50 gives 10, 150 gives 10, 300 gives 15, 1000 gives 50, 5000 gives 250', function (int $points, int $fee) {
    $response = T::get(T::poster(0, tier: 2), '/api/v1/tasks/quote', ['points' => $points])->assertOk();

    expect($response->json('data.fee'))->toBe($fee);
})->with([[50, 10], [150, 10], [300, 15], [1000, 50], [5000, 250]]);

it('follows the tier for max_points: 0, 1000 and 5000', function (int $tier, int $max) {
    $response = T::get(T::poster(0, tier: $tier), '/api/v1/tasks/quote', ['points' => 300])->assertOk();

    expect($response->json('data.max_points'))->toBe($max);
})->with([[0, 0], [1, 1000], [2, 5000]]);

it('follows the tier limits and the fee rate from settings', function () {
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['tier1_max_task' => 400] + $limits->value])->save();
    $fees = Setting::query()->findOrFail('fees');
    $fees->forceFill(['value' => ['rate_percent' => 10, 'min' => 20] + $fees->value])->save();
    Settings::flush();

    $data = T::get(T::poster(0), '/api/v1/tasks/quote', ['points' => 300])->assertOk()->json('data');

    expect($data['max_points'])->toBe(400)->and($data['fee'])->toBe(30);
});

it('moves no points and creates no task', function () {
    $user = T::poster(500);
    $before = W::state();

    T::get($user, '/api/v1/tasks/quote', ['points' => 300])->assertOk();

    expect(W::state())->toBe($before)
        ->and(Task::query()->count())->toBe(0)
        ->and(LedgerEntry::query()->count())->toBe($before['rows']);
});

it('quotes a suspended user, since it is read-only', function () {
    $user = T::poster(0);
    $user->forceFill(['status' => UserStatus::Suspended])->save();

    T::get($user, '/api/v1/tasks/quote', ['points' => 300])->assertOk();
});

it('rejects a missing or non-integer points value with 422 on points (:dataset)', function (array $query) {
    AuthFixtures::assertValidationError(T::get(T::poster(0), '/api/v1/tasks/quote', $query), 'points');
})->with([
    'missing' => [[]],
    'a word' => [['points' => 'many']],
    'a decimal' => [['points' => '300.5']],
    'zero' => [['points' => 0]],
    'negative' => [['points' => -5]],
]);

it('requires authentication', function () {
    $this->getJson('/api/v1/tasks/quote?points=300')->assertUnauthorized();
});

it('is not shadowed by the task detail route', function () {
    $response = T::get(T::poster(0), '/api/v1/tasks/quote', ['points' => 300]);

    expect($response->json('data.points'))->toBe(300);
});
