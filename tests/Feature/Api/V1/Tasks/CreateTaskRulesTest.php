<?php

use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\ModerationWord;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Support\Settings;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => T::bootApi('tasks.store'));

function nothingWritten(array $before): void
{
    expect(Task::query()->withTrashed()->count())->toBe($before['tasks'])
        ->and(TaskLocation::query()->count())->toBe($before['locations'])
        ->and(W::state())->toBe($before['wallet']);
}

/**
 * @return array{tasks: int, locations: int, wallet: array<string, mixed>}
 */
function snapshotRows(): array
{
    return ['tasks' => Task::query()->withTrashed()->count(), 'locations' => TaskLocation::query()->count(), 'wallet' => W::state()];
}

// --- account and tier ---------------------------------------------------------

it('refuses tier 0 with 403 TIER_TOO_LOW and writes nothing', function () {
    $poster = T::poster(0, tier: 0);
    $before = snapshotRows();

    assertErrorShape(T::post($poster, T::payload()), 403, 'TIER_TOO_LOW');

    nothingWritten($before);
});

it('refuses a suspended poster with 403 ACCOUNT_SUSPENDED and writes nothing', function () {
    $poster = T::poster(1000);
    $poster->forceFill(['status' => UserStatus::Suspended, 'suspended_reason' => 'Repeated no-shows'])->save();
    $before = snapshotRows();

    assertErrorShape(T::post($poster, T::payload()), 403, 'ACCOUNT_SUSPENDED');

    nothingWritten($before);
});

// --- points ---------------------------------------------------------------------

it('lets tier 1 offer up to 1000 and refuses 1001 with POINTS_OVER_TIER_LIMIT', function () {
    $poster = T::poster(3000);

    T::post($poster, T::payload(['points' => 1000]))->assertCreated();
    $before = snapshotRows();
    $response = T::post($poster, T::payload(['points' => 1001]));

    assertErrorShape($response, 422, 'POINTS_OVER_TIER_LIMIT');
    expect($response->json('errors.max'))->toBe(1000)
        ->and($response->json('errors.points'))->toBeArray()->toHaveCount(1);
    nothingWritten($before);
});

it('lets tier 2 offer up to 5000 and refuses 5001 with POINTS_OVER_TIER_LIMIT', function () {
    $poster = T::poster(11000, tier: 2);

    T::post($poster, T::payload(['points' => 5000]))->assertCreated();
    $response = T::post($poster, T::payload(['points' => 5001]));

    assertErrorShape($response, 422, 'POINTS_OVER_TIER_LIMIT');
    expect($response->json('errors.max'))->toBe(5000);
});

it('accepts exactly the minimum of 50 points', function () {
    T::post(T::poster(1000), T::payload(['points' => 50]))->assertCreated();
});

it('refuses 49 points as a validation error on points', function () {
    AuthFixtures::assertValidationError(T::post(T::poster(1000), T::payload(['points' => 49])), 'points');
});

it('reads the tier limits and the minimum from settings', function () {
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['tier1_max_task' => 400, 'task_min' => 120] + $limits->value])->save();
    Settings::flush();
    $poster = T::poster(2000);

    T::post($poster, T::payload(['points' => 400]))->assertCreated();
    assertErrorShape(T::post($poster, T::payload(['points' => 401])), 422, 'POINTS_OVER_TIER_LIMIT');
    AuthFixtures::assertValidationError(T::post($poster, T::payload(['points' => 119])), 'points');
});

// --- deadline window ------------------------------------------------------------

it('accepts a deadline at the edges of the window: now + 60 minutes and now + 30 days', function (string $offset) {
    $this->freezeSecond();
    $deadline = match ($offset) {
        '60 minutes' => now()->addMinutes(60),
        '30 days' => now()->addDays(30),
    };

    T::post(T::poster(1000), T::payload(['deadline_at' => $deadline->toIso8601ZuluString()]))->assertCreated();
})->with(['60 minutes', '30 days']);

it('refuses a deadline outside the window with 422 on deadline_at (:dataset)', function (string $offset) {
    $this->freezeSecond();
    $deadline = match ($offset) {
        '59 minutes' => now()->addMinutes(59),
        'in the past' => now()->subHour(),
        'now' => now(),
        '30 days and 1 minute' => now()->addDays(30)->addMinute(),
        '60 days' => now()->addDays(60),
    };
    $poster = T::poster(1000);
    $before = snapshotRows();

    AuthFixtures::assertValidationError(T::post($poster, T::payload(['deadline_at' => $deadline->toIso8601ZuluString()])), 'deadline_at');

    nothingWritten($before);
})->with(['59 minutes', 'in the past', 'now', '30 days and 1 minute', '60 days']);

it('reads the deadline window from settings', function () {
    $this->freezeSecond();
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['task_deadline_min_minutes' => 120, 'task_deadline_max_days' => 7] + $limits->value])->save();
    Settings::flush();
    $poster = T::poster(1000);

    AuthFixtures::assertValidationError(T::post($poster, T::payload(['deadline_at' => now()->addMinutes(119)->toIso8601ZuluString()])), 'deadline_at');
    AuthFixtures::assertValidationError(T::post($poster, T::payload(['deadline_at' => now()->addDays(7)->addMinute()->toIso8601ZuluString()])), 'deadline_at');
    T::post($poster, T::payload(['deadline_at' => now()->addMinutes(120)->toIso8601ZuluString()]))->assertCreated();
});

// --- open task limit ------------------------------------------------------------

it('refuses the 6th open task with 409 LIMIT_REACHED', function () {
    $poster = T::poster(1000);
    Task::factory()->count(5)->create(['poster_id' => $poster->id, 'status' => TaskStatus::Open, 'barangay_id' => T::barangay()->id]);
    $before = snapshotRows();

    $response = T::post($poster, T::payload());

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors'))->toBe(['limit' => 'max_open_tasks_per_user', 'max' => 5]);
    nothingWritten($before);
});

it('counts held tasks toward the open limit', function () {
    $poster = T::poster(1000);
    Task::factory()->count(4)->create(['poster_id' => $poster->id, 'barangay_id' => T::barangay()->id]);
    Task::factory()->create(['poster_id' => $poster->id, 'barangay_id' => T::barangay()->id, 'moderation' => TaskModeration::Held]);

    assertErrorShape(T::post($poster, T::payload()), 409, 'LIMIT_REACHED');
});

it('does not count cancelled, completed, assigned, deleted or other posters\' tasks', function () {
    $poster = T::poster(1000);
    $base = ['barangay_id' => T::barangay()->id];
    Task::factory()->count(4)->create(['poster_id' => $poster->id] + $base);
    Task::factory()->create(['poster_id' => $poster->id, 'status' => TaskStatus::Cancelled] + $base);
    Task::factory()->completed()->create(['poster_id' => $poster->id] + $base);
    Task::factory()->create(['poster_id' => $poster->id, 'status' => TaskStatus::Assigned, 'worker_id' => T::viewer()->id] + $base);
    Task::factory()->create(['poster_id' => $poster->id] + $base)->delete();
    Task::factory()->count(5)->create(['poster_id' => T::viewer()->id] + $base);

    T::post($poster, T::payload())->assertCreated();
});

it('reads the open task limit from settings', function () {
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['max_open_tasks_per_user' => 2] + $limits->value])->save();
    Settings::flush();
    $poster = T::poster(1000);

    T::post($poster, T::payload(['points' => 50]))->assertCreated();
    T::post($poster, T::payload(['points' => 50]))->assertCreated();
    $response = T::post($poster, T::payload(['points' => 50]));

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors.max'))->toBe(2);
});

// --- moderation -----------------------------------------------------------------

it('blocks a post whose text holds a block word, never names the word, and writes nothing (:dataset)', function (string $field) {
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => ModerationAction::Block, 'language' => ModerationLanguage::Ceb]);
    $poster = T::poster(1000);
    $before = snapshotRows();

    $response = T::post($poster, T::payload([$field => 'This text has a Forbiddenword inside it, ok']));

    assertErrorShape($response, 422, 'CONTENT_BLOCKED');
    expect($response->json('errors'))->toBe(['fields' => [$field]])
        ->and(strtolower($response->getContent()))->not->toContain('forbiddenword');
    nothingWritten($before);
})->with(['title', 'description', 'landmark', 'address_text']);

it('holds a post with a review word: 201, moderation held, points locked', function () {
    ModerationWord::factory()->create(['word' => 'suspectword', 'action' => ModerationAction::Review]);
    $poster = T::poster(1000);

    $response = T::post($poster, T::payload(['title' => 'A suspectword task']))->assertCreated();

    $task = Task::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    expect($response->json('data.moderation'))->toBe('held')
        ->and($task->moderation)->toBe(TaskModeration::Held)
        ->and($task->status)->toBe(TaskStatus::Open)
        ->and(W::wallet($poster)->locked)->toBe(300)
        ->and(W::wallet($poster)->available)->toBe(700);
});

it('blocks when a block word and a review word are both present', function () {
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => ModerationAction::Block]);
    ModerationWord::factory()->create(['word' => 'suspectword', 'action' => ModerationAction::Review]);

    $response = T::post(T::poster(1000), T::payload(['title' => 'suspectword title', 'description' => 'and a forbiddenword description']));

    assertErrorShape($response, 422, 'CONTENT_BLOCKED');
});

it('applies a moderation word added after a first successful post', function () {
    $poster = T::poster(1000);
    T::post($poster, T::payload(['points' => 50, 'title' => 'Latebanned job here']))->assertCreated();

    ModerationWord::factory()->create(['word' => 'latebanned', 'action' => ModerationAction::Block]);

    assertErrorShape(T::post($poster, T::payload(['points' => 50, 'title' => 'Latebanned job here'])), 422, 'CONTENT_BLOCKED');
});

// --- service area ---------------------------------------------------------------

it('refuses a pin outside every active barangay with 422 OUTSIDE_SERVICE_AREA and writes nothing', function () {
    $poster = T::poster(1000);
    $before = snapshotRows();

    $response = T::post($poster, T::payload(['lat' => 9.4500, 'lng' => 123.4500]));

    assertErrorShape($response, 422, 'OUTSIDE_SERVICE_AREA');
    nothingWritten($before);
});

it('refuses a pin when the only barangay near it is inactive', function () {
    T::barangay()->forceFill(['active' => false])->save();

    assertErrorShape(T::post(T::poster(1000), T::payload()), 422, 'OUTSIDE_SERVICE_AREA');
});

it('checks the tier before the points, and the points before the open limit', function () {
    $tier0 = T::poster(0, tier: 0);
    assertErrorShape(T::post($tier0, T::payload(['points' => 99999, 'deadline_at' => now()->subDay()->toIso8601ZuluString()])), 403, 'TIER_TOO_LOW');

    $poster = T::poster(1000);
    Task::factory()->count(5)->create(['poster_id' => $poster->id, 'barangay_id' => T::barangay()->id]);
    assertErrorShape(T::post($poster, T::payload(['points' => 5000])), 422, 'POINTS_OVER_TIER_LIMIT');
});
