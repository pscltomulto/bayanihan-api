<?php

use App\Models\Task;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.store'));

it('refuses invisible format characters in the task text with 422 (:dataset)', function (string $field, string $char) {
    $payload = T::payload();
    $payload[$field] = mb_substr($payload[$field], 0, 4).$char.mb_substr($payload[$field], 4);

    AuthFixtures::assertValidationError(T::post(T::poster(1000), $payload), $field);
    expect(Task::query()->count())->toBe(0);
})->with([
    'zero-width space in the title' => ['title', "\u{200B}"],
    'zero-width joiner in the description' => ['description', "\u{200D}"],
    'soft hyphen in the landmark' => ['landmark', "\u{00AD}"],
    'right-to-left override in the address' => ['address_text', "\u{202E}"],
    'byte order mark in the title' => ['title', "\u{FEFF}"],
]);

it('accepts accented and Filipino text', function () {
    T::post(T::poster(1000), T::payload(['title' => 'Paglilinis ng bahay sa Piñahan', 'description' => 'Kailangan ng tulong sa paglilinis, salamat po. Café sa tabi.']))->assertCreated();
});
