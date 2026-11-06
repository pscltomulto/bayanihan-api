<?php

use App\Enums\NotificationKind;
use App\Exceptions\Domain\AlreadyRated;
use App\Exceptions\Domain\CancelNeedsAgreement;
use App\Exceptions\Domain\CancelRequestCooldown;
use App\Exceptions\Domain\CancelRequestPending;
use App\Exceptions\Domain\DisputeResolved;
use App\Exceptions\Domain\DisputeWindowClosed;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\RatingClosed;
use App\Exceptions\Domain\StatementAlreadyGiven;
use Illuminate\Support\Facades\Route;

/*
| Plan task 1: the seven Phase 7 domain exceptions. Like ChatLocked, each
| takes the value of its one errors key (an ISO time or poster|worker) as the
| first constructor argument and an optional message last.
*/

it('renders each Phase 7 domain exception in the API envelope with its status, code and errors (:dataset)', function (Closure $make, string $code, array $errors) {
    Route::middleware('api')->get('api/v1/_test/phase7', fn () => throw $make());

    $response = $this->getJson('/api/v1/_test/phase7');

    assertErrorShape($response, 409, $code);
    expect($response->json('errors'))->toBe($errors)
        ->and($response->json('message'))->not->toBe('');
})->with([
    'already rated' => [fn () => new AlreadyRated('2026-11-05T07:00:00Z'), 'ALREADY_RATED', ['rated_at' => '2026-11-05T07:00:00Z']],
    'rating closed' => [fn () => new RatingClosed('2026-11-19T07:00:00Z'), 'RATING_CLOSED', ['rate_until' => '2026-11-19T07:00:00Z']],
    'dispute window closed' => [fn () => new DisputeWindowClosed('2026-11-06T07:00:00Z'), 'DISPUTE_WINDOW_CLOSED', ['auto_release_at' => '2026-11-06T07:00:00Z']],
    'statement already given' => [fn () => new StatementAlreadyGiven, 'STATEMENT_ALREADY_GIVEN', []],
    'dispute resolved' => [fn () => new DisputeResolved, 'DISPUTE_RESOLVED', []],
    'cancel needs agreement' => [fn () => new CancelNeedsAgreement('2026-11-07T07:00:00Z'), 'CANCEL_NEEDS_AGREEMENT', ['no_start_at' => '2026-11-07T07:00:00Z']],
    'cancel request pending' => [fn () => new CancelRequestPending('worker'), 'CANCEL_REQUEST_PENDING', ['requested_by' => 'worker']],
    'cancel request cooldown (fix round 1)' => [fn () => new CancelRequestCooldown('2026-11-06T19:00:00Z'), 'CANCEL_REQUEST_COOLDOWN', ['retry_at' => '2026-11-06T19:00:00Z']],
]);

it('renders an empty errors object, not a list, for the exceptions without details', function (Closure $make, string $code) {
    Route::middleware('api')->get('api/v1/_test/phase7-empty', fn () => throw $make());

    $response = $this->getJson('/api/v1/_test/phase7-empty');

    assertErrorShape($response, 409, $code);
    expect((string) $response->getContent())->toContain('"errors":{}');
})->with([
    'statement already given' => [fn () => new StatementAlreadyGiven, 'STATEMENT_ALREADY_GIVEN'],
    'dispute resolved' => [fn () => new DisputeResolved, 'DISPUTE_RESOLVED'],
]);

it('extends the domain exception base class', function (string $class) {
    expect(is_subclass_of($class, DomainException::class))->toBeTrue();
})->with([AlreadyRated::class, RatingClosed::class, DisputeWindowClosed::class, StatementAlreadyGiven::class, DisputeResolved::class, CancelNeedsAgreement::class, CancelRequestPending::class, CancelRequestCooldown::class]);

it('has the cancel_requested notification kind', function () {
    expect(NotificationKind::from('cancel_requested'))->toBe(NotificationKind::CancelRequested);
});
