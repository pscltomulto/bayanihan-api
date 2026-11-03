<?php

use App\Enums\TaskPhotoKind;
use App\Exceptions\Domain\ChatLocked;
use App\Exceptions\Domain\ChatNotOpen;
use App\Exceptions\Domain\DomainException;
use Illuminate\Support\Facades\Route;

it('renders each Phase 6 domain exception in the API envelope with its status, code, errors and default message (:dataset)', function (Closure $make, int $status, string $code, array $errors, string $message) {
    Route::middleware('api')->get('api/v1/_test/phase6', fn () => throw $make());

    $response = $this->getJson('/api/v1/_test/phase6');

    assertErrorShape($response, $status, $code);
    expect($response->json('errors'))->toBe($errors)
        ->and($response->json('message'))->toBe($message);
})->with([
    'chat locked' => [fn () => new ChatLocked('2026-11-10T07:00:00Z'), 409, 'CHAT_LOCKED', ['locked_at' => '2026-11-10T07:00:00Z'], 'This chat is closed.'],
    'chat not open' => [fn () => new ChatNotOpen, 409, 'CHAT_NOT_OPEN', [], 'The chat opens when a worker is picked.'],
]);

it('lets a message override the default of each Phase 6 exception', function (Closure $make) {
    expect($make()->getMessage())->toBe('Custom text.');
})->with([
    'chat locked' => [fn () => new ChatLocked('2026-11-10T07:00:00Z', 'Custom text.')],
    'chat not open' => [fn () => new ChatNotOpen('Custom text.')],
]);

it('extends the domain exception base class', function (string $class) {
    expect(is_subclass_of($class, DomainException::class))->toBeTrue();
})->with([ChatLocked::class, ChatNotOpen::class]);

it('has the before photo kind next to task and proof', function () {
    expect(TaskPhotoKind::from('before'))->toBe(TaskPhotoKind::Before)
        ->and(array_map(fn ($case) => $case->value, TaskPhotoKind::cases()))->toEqualCanonicalizing(['task', 'proof', 'before']);
});

it('configures the push driver from PUSH_DRIVER with the FCM project and credentials', function () {
    expect(array_keys((array) config('bayanihan.push')))->toEqualCanonicalizing(['driver', 'fcm'])
        ->and(array_keys((array) config('bayanihan.push.fcm')))->toEqualCanonicalizing(['project_id', 'credentials'])
        ->and((string) file_get_contents(base_path('.env.example')))->toContain('PUSH_DRIVER=');
});
