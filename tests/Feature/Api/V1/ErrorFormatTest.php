<?php

use App\Exceptions\Domain\DomainException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('api')->prefix('api/v1/_test')->group(function () {
        Route::post('validation', fn () => request()->validate(['name' => 'required']));
        Route::get('auth', fn () => 'ok')->middleware('auth:sanctum');
        Route::get('authorization', function () {
            throw new AuthorizationException('Nope.');
        });
        Route::get('gate', function () {
            Gate::authorize('never');
        });
        Route::get('forbidden', fn () => abort(403));
        Route::get('model-not-found', fn () => throw (new ModelNotFoundException)->setModel(User::class, [0]));
        Route::get('throttled', fn () => 'ok')->middleware('throttle:1,1');
        Route::get('domain-default', function () {
            throw new class('Task is not open.') extends DomainException
            {
                public function errorCode(): string
                {
                    return 'TASK_NOT_OPEN';
                }
            };
        });
        Route::get('domain-custom-status', function () {
            throw new class('Locked.') extends DomainException
            {
                public function errorCode(): string
                {
                    return 'TASK_LOCKED';
                }

                public function status(): int
                {
                    return 423;
                }
            };
        });
        Route::get('boom', function () {
            throw new RuntimeException('secret database password leaked');
        });
    });
});

function assertErrorShape($response, int $status, string $code): void
{
    $response->assertStatus($status);
    $body = $response->json();
    expect($body)->toHaveKeys(['message', 'code', 'errors'])
        ->and($body['message'])->toBeString()
        ->and($body['code'])->toBe($code)
        ->and($body['code'])->toMatch('/^[A-Z][A-Z0-9_]*$/');
}

it('renders validation errors as 422 VALIDATION_FAILED with field messages', function () {
    $response = $this->postJson('/api/v1/_test/validation', []);

    assertErrorShape($response, 422, 'VALIDATION_FAILED');
    $response->assertJsonPath('errors.name.0', 'The name field is required.');
});

it('renders unauthenticated requests as 401 UNAUTHENTICATED', function () {
    assertErrorShape($this->getJson('/api/v1/_test/auth'), 401, 'UNAUTHENTICATED');
});

it('renders an AuthorizationException as 403 FORBIDDEN', function () {
    assertErrorShape($this->getJson('/api/v1/_test/authorization'), 403, 'FORBIDDEN');
});

it('renders a denied gate check as 403 FORBIDDEN', function () {
    assertErrorShape($this->getJson('/api/v1/_test/gate'), 403, 'FORBIDDEN');
});

it('renders an abort(403) as 403 FORBIDDEN', function () {
    assertErrorShape($this->getJson('/api/v1/_test/forbidden'), 403, 'FORBIDDEN');
});

it('renders a ModelNotFoundException as 404 NOT_FOUND', function () {
    assertErrorShape($this->getJson('/api/v1/_test/model-not-found'), 404, 'NOT_FOUND');
});

it('renders an unknown api route as 404 NOT_FOUND', function () {
    assertErrorShape($this->getJson('/api/v1/does-not-exist'), 404, 'NOT_FOUND');
});

it('renders a wrong HTTP method as 405 METHOD_NOT_ALLOWED', function () {
    assertErrorShape($this->postJson('/api/v1/health'), 405, 'METHOD_NOT_ALLOWED');
});

it('renders a throttled request as 429 TOO_MANY_REQUESTS', function () {
    $this->getJson('/api/v1/_test/throttled')->assertOk();

    assertErrorShape($this->getJson('/api/v1/_test/throttled'), 429, 'TOO_MANY_REQUESTS');
});

it('renders a domain exception with status 409 by default and its own code', function () {
    $response = $this->getJson('/api/v1/_test/domain-default');

    assertErrorShape($response, 409, 'TASK_NOT_OPEN');
    $response->assertJsonPath('message', 'Task is not open.');
});

it('renders a domain exception with an overridden status', function () {
    assertErrorShape($this->getJson('/api/v1/_test/domain-custom-status'), 423, 'TASK_LOCKED');
});

it('renders any other throwable as 500 SERVER_ERROR', function () {
    assertErrorShape($this->getJson('/api/v1/_test/boom'), 500, 'SERVER_ERROR');
});

it('hides the original exception message of a 500 when debug is off', function () {
    config(['app.debug' => false]);

    $response = $this->getJson('/api/v1/_test/boom');

    assertErrorShape($response, 500, 'SERVER_ERROR');
    $response->assertJsonPath('message', 'Server error.');
    expect($response->getContent())->not->toContain('secret database password leaked');
});

it('serialises empty errors as a JSON object, not an array', function () {
    $response = $this->getJson('/api/v1/does-not-exist');

    expect($response->getContent())->toContain('"errors":{}');
});

it('uses the JSON error shape for api paths even without an Accept header', function () {
    $response = $this->get('/api/v1/does-not-exist', ['Accept' => 'text/html']);

    assertErrorShape($response, 404, 'NOT_FOUND');
});

it('leaves non-api routes alone', function () {
    $response = $this->get('/nonexistent-web-page');

    $response->assertNotFound();
    expect($response->headers->get('Content-Type'))->not->toContain('json');
});
