<?php

use App\Exceptions\Domain\ConsentRequired;
use App\Models\Category;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Validation\ValidationException;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => T::bootApi('tasks.store'));

it('answers a replayed key of a soft-deleted task with 409 IDEMPOTENCY_CONFLICT, not 500', function () {
    $poster = T::poster(1000);
    $first = T::post($poster, T::payload(['deadline_at' => T::deadline(2)]), 'deleted-key-0001')->assertCreated();
    Task::query()->where('ulid', $first->json('data.ulid'))->firstOrFail()->delete();
    $before = W::state();

    assertErrorShape(T::post($poster, T::payload(['deadline_at' => T::deadline(2)]), 'deleted-key-0001'), 409, 'IDEMPOTENCY_CONFLICT');

    expect(Task::withTrashed()->count())->toBe(1)->and(W::state())->toBe($before);
});

it('refuses a category deactivated after validation with a 422 on category', function () {
    $poster = T::poster(1000);
    Category::query()->where('key', 'car_wash')->update(['active' => false]);

    try {
        app(TaskService::class)->create($poster, T::payload(), 'mid-request-0001');
        $this->fail('No validation error was thrown.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('category');
    }

    expect(Task::query()->count())->toBe(0);
});

it('refuses a poster whose consent lapsed after the gate with CONSENT_REQUIRED and stores nothing', function () {
    $poster = T::poster(1000);
    config()->set('bayanihan.legal.terms_version', '2027-05-01');

    expect(fn () => app(TaskService::class)->create($poster, T::payload(), 'consent-lapsed-0001'))->toThrow(ConsentRequired::class)
        ->and(Task::query()->count())->toBe(0);
});
