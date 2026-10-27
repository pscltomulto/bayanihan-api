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
    'word joiner in the description' => ['description', "\u{2060}"],
    'soft hyphen in the landmark' => ['landmark', "\u{00AD}"],
    'right-to-left override in the address' => ['address_text', "\u{202E}"],
    'left-to-right embedding in the description' => ['description', "\u{202A}"],
    'right-to-left isolate in the title' => ['title', "\u{2067}"],
    'pop directional isolate in the landmark' => ['landmark', "\u{2069}"],
    'byte order mark in the title' => ['title', "\u{FEFF}"],
    'right-to-left mark in the title' => ['title', "\u{200F}"],
    'Arabic letter mark in the description' => ['description', "\u{061C}"],
    'tag letter in the landmark' => ['landmark', "\u{E0041}"],
    'Hangul filler in the address' => ['address_text', "\u{3164}"],
    'halfwidth Hangul filler in the title' => ['title', "\u{FFA0}"],
    'zero-width non-joiner in the description' => ['description', "\u{200C}"],
]);

it('accepts emoji sequences joined with a zero-width joiner (:dataset)', function (string $title) {
    T::post(T::poster(1000), T::payload(['title' => $title]))->assertCreated();
})->with([
    'family' => ["Bantay ng bata \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"],
    'rainbow flag' => ["Pride party setup \u{1F3F3}\u{FE0F}\u{200D}\u{1F308}"],
]);

it('refuses text that is not valid UTF-8 with 422 (:dataset)', function (string $field) {
    app('auth')->forgetGuards();
    $payload = T::payload([$field => "Hugas ng kotse \xC3\x28 sa Rizal Boulevard"]);

    $response = $this->withToken(AuthFixtures::token(T::poster(1000)))
        ->post('/api/v1/tasks', $payload, ['Accept' => 'application/json', 'Idempotency-Key' => 'utf8-check-0001']);

    AuthFixtures::assertValidationError($response, $field);
    expect(Task::query()->count())->toBe(0);
})->with(['title', 'description', 'landmark', 'address_text']);

it('accepts accented and Filipino text', function () {
    T::post(T::poster(1000), T::payload(['title' => 'Paglilinis ng bahay sa Piñahan', 'description' => 'Kailangan ng tulong sa paglilinis, salamat po. Café sa tabi.']))->assertCreated();
});
