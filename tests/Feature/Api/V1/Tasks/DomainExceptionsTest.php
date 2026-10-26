<?php

use App\Exceptions\Domain\ContentBlocked;
use App\Exceptions\Domain\InvalidTransition;
use App\Exceptions\Domain\LimitReached;
use App\Exceptions\Domain\OutsideServiceArea;
use App\Exceptions\Domain\PointsOverTierLimit;
use App\Models\Setting;
use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\Route;

it('renders each Phase 4 domain exception in the API envelope with its status and code', function (Closure $make, int $status, string $code, array $errors) {
    Route::middleware('api')->get('api/v1/_test/phase4', fn () => throw $make());

    $response = $this->getJson('/api/v1/_test/phase4');

    assertErrorShape($response, $status, $code);
    expect($response->json('errors'))->toBe($errors);
})->with([
    'invalid transition' => [fn () => new InvalidTransition('assigned'), 409, 'INVALID_TRANSITION', ['status' => 'assigned']],
    'limit reached' => [fn () => new LimitReached('max_open_tasks_per_user', 5), 409, 'LIMIT_REACHED', ['limit' => 'max_open_tasks_per_user', 'max' => 5]],
    'content blocked' => [fn () => new ContentBlocked(['description']), 422, 'CONTENT_BLOCKED', ['fields' => ['description']]],
]);

it('renders OutsideServiceArea as 422 OUTSIDE_SERVICE_AREA with an empty errors object', function () {
    Route::middleware('api')->get('api/v1/_test/outside', fn () => throw new OutsideServiceArea);

    $response = $this->getJson('/api/v1/_test/outside');

    assertErrorShape($response, 422, 'OUTSIDE_SERVICE_AREA');
    expect($response->getContent())->toContain('"errors":{}');
});

it('renders PointsOverTierLimit as 422 with a points message list and the max', function () {
    Route::middleware('api')->get('api/v1/_test/over', fn () => throw new PointsOverTierLimit(1000));

    $response = $this->getJson('/api/v1/_test/over');

    assertErrorShape($response, 422, 'POINTS_OVER_TIER_LIMIT');
    expect($response->json('errors.max'))->toBe(1000)
        ->and($response->json('errors.points'))->toBeArray()->toHaveCount(1)
        ->and($response->json('errors.points.0'))->toBeString();
});

it('never puts the matched word in a ContentBlocked response', function () {
    Route::middleware('api')->get('api/v1/_test/blocked', fn () => throw new ContentBlocked(['title', 'description']));

    $response = $this->getJson('/api/v1/_test/blocked');

    assertErrorShape($response, 422, 'CONTENT_BLOCKED');
    expect($response->json('errors'))->toBe(['fields' => ['title', 'description']]);
});

it('adds the three Phase 4 limits when SettingSeeder runs over a limits row that lacks them', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['tier1_max_task' => 777, 'task_min' => 80]])->save();

    (new SettingSeeder)->run();
    Settings::flush();

    expect(Settings::get('limits.task_deadline_min_minutes'))->toBe(60)
        ->and(Settings::get('limits.task_deadline_max_days'))->toBe(30)
        ->and(Settings::get('limits.max_task_photos'))->toBe(4);
});

it('keeps every owner-changed limit when the new keys are merged in', function () {
    (new Setting)->forceFill(['key' => 'limits', 'value' => ['tier1_max_task' => 777, 'task_min' => 80, 'max_open_tasks_per_user' => 9]])->save();

    (new SettingSeeder)->run();
    Settings::flush();

    expect(Settings::get('limits.tier1_max_task'))->toBe(777)
        ->and(Settings::get('limits.task_min'))->toBe(80)
        ->and(Settings::get('limits.max_open_tasks_per_user'))->toBe(9);
});

it('does not overwrite an owner-changed value of a new Phase 4 key on re-seed', function () {
    (new SettingSeeder)->run();
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['max_task_photos' => 2, 'task_deadline_max_days' => 14] + $limits->value])->save();

    (new SettingSeeder)->run();
    Settings::flush();

    expect(Settings::get('limits.max_task_photos'))->toBe(2)
        ->and(Settings::get('limits.task_deadline_max_days'))->toBe(14)
        ->and(Settings::get('limits.task_deadline_min_minutes'))->toBe(60);
});
