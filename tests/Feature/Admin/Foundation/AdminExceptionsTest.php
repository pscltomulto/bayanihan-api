<?php

use App\Exceptions\Domain\AdminSelfAction;
use App\Exceptions\Domain\DisputeNotReady;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\InvalidSplit;
use App\Exceptions\Domain\LastOwner;
use App\Exceptions\Domain\ReportNotOpen;
use App\Exceptions\Domain\TaskNotModeratable;
use App\Exceptions\Domain\VerificationNotPending;
use App\Http\Middleware\HandleAdminInertiaRequests;
use Illuminate\Support\Facades\Route;
use Tests\Support\AdminFixtures as AF;

/*
| Plan task 1: the six Phase 8 domain exceptions. Like the Phase 7 ones, an
| exception with one errors key takes its value as the first constructor
| argument and an optional message last.
|
| The API renders them in the usual envelope. The console (web +
| HandleAdminInertiaRequests) never answers JSON: a refusal redirects back
| with props.flash.error = {code, message}, except AdminSelfAction, which is a
| 403 and renders the Admin/Error page with its code.
*/

dataset('phase 8 exceptions', [
    'admin self action' => [fn () => new AdminSelfAction, 403, 'ADMIN_SELF_ACTION', []],
    'dispute not ready' => [fn () => new DisputeNotReady('2026-11-07T07:00:00Z'), 409, 'DISPUTE_NOT_READY', ['response_due_at' => '2026-11-07T07:00:00Z']],
    'invalid split' => [fn () => new InvalidSplit, 422, 'INVALID_SPLIT', []],
    'report not open' => [fn () => new ReportNotOpen, 409, 'REPORT_NOT_OPEN', []],
    'task not moderatable' => [fn () => new TaskNotModeratable, 409, 'TASK_NOT_MODERATABLE', []],
    'last owner' => [fn () => new LastOwner, 409, 'LAST_OWNER', []],
]);

it('renders each Phase 8 domain exception in the API envelope with its status, code and errors (:dataset)', function (Closure $make, int $status, string $code, array $errors) {
    Route::middleware('api')->get('api/v1/_test/phase8', fn () => throw $make());

    $response = $this->getJson('/api/v1/_test/phase8');

    assertErrorShape($response, $status, $code);
    expect($response->json('errors'))->toBe($errors)
        ->and($response->json('message'))->not->toBe('');
})->with('phase 8 exceptions');

it('extends the domain exception base class (:dataset)', function (Closure $make) {
    expect($make())->toBeInstanceOf(DomainException::class);
})->with('phase 8 exceptions');

it('renders a console refusal as a redirect back with the code in the error flash (:dataset)', function (Closure $make, int $status, string $code) {
    Route::middleware(['web', HandleAdminInertiaRequests::class, 'auth:admin'])->post('admin/_test/phase8', fn () => throw $make());
    $staff = AF::staff('admin');

    $response = AF::post($staff, '/admin/_test/phase8');

    AF::assertFlashError($response, $code);
})->with([
    'dispute not ready' => [fn () => new DisputeNotReady('2026-11-07T07:00:00Z'), 409, 'DISPUTE_NOT_READY'],
    'invalid split' => [fn () => new InvalidSplit, 422, 'INVALID_SPLIT'],
    'report not open' => [fn () => new ReportNotOpen, 409, 'REPORT_NOT_OPEN'],
    'task not moderatable' => [fn () => new TaskNotModeratable, 409, 'TASK_NOT_MODERATABLE'],
    'last owner' => [fn () => new LastOwner, 409, 'LAST_OWNER'],
]);

it('never answers a console refusal with a JSON body', function () {
    Route::middleware(['web', HandleAdminInertiaRequests::class, 'auth:admin'])->post('admin/_test/phase8-json', fn () => throw new ReportNotOpen);
    $staff = AF::staff('admin');

    $response = AF::post($staff, '/admin/_test/phase8-json');

    $response->assertRedirect();
    expect($response->headers->get('Content-Type'))->not->toContain('application/json');
});

it('renders a self-action refusal in the console as the 403 error page with ADMIN_SELF_ACTION', function () {
    Route::middleware(['web', HandleAdminInertiaRequests::class, 'auth:admin'])->post('admin/_test/phase8-self', fn () => throw new AdminSelfAction);
    $staff = AF::staff('admin');

    AF::assertSelfRefused(AF::post($staff, '/admin/_test/phase8-self'));
});

it('renders an existing domain refusal in the console the same way (VERIFICATION_NOT_PENDING)', function () {
    Route::middleware(['web', HandleAdminInertiaRequests::class, 'auth:admin'])->post('admin/_test/phase8-existing', fn () => throw new VerificationNotPending);
    $staff = AF::staff('admin');

    AF::assertFlashError(AF::post($staff, '/admin/_test/phase8-existing'), 'VERIFICATION_NOT_PENDING');
});
