<?php

use App\Exceptions\Domain\DomainException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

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
        Route::get('deny-not-found', function () {
            Gate::define('hidden', fn (?User $user) => Response::denyAsNotFound());
            Gate::authorize('hidden');
        });
        Route::get('abort-500', fn () => abort(500, 'secret detail'));
        Route::get('abort-503', fn () => abort(503, 'down secret'));
        Route::get('abort-502', fn () => abort(502, 'gateway secret'));
        Route::get('abort-422', fn () => abort(422, 'custom'));
        Route::get('abort-418', fn () => abort(418, 'teapot secret'));
        Route::get('custom-validation', fn () => throw ValidationException::withMessages(['a' => 'bad'])->status(400));
        Route::get('http-response', fn () => throw new HttpResponseException(response()->json(['custom' => true], 202)));
        Route::get('boom', function () {
            throw new RuntimeException('secret database password leaked');
        });
    });
});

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

it('does not leak the model class or id on a ModelNotFoundException', function () {
    $response = $this->getJson('/api/v1/_test/model-not-found');

    $response->assertJsonPath('message', 'Resource not found.');
    expect($response->getContent())->not->toContain('App\\\\Models')->not->toContain('No query results');
});

it('renders an unknown api route as 404 NOT_FOUND with a fixed message', function () {
    $response = $this->getJson('/api/v1/does-not-exist');

    assertErrorShape($response, 404, 'NOT_FOUND');
    $response->assertJsonPath('message', 'Resource not found.');
});

it('renders denyAsNotFound as 404 NOT_FOUND', function () {
    assertErrorShape($this->getJson('/api/v1/_test/deny-not-found'), 404, 'NOT_FOUND');
});

it('does not echo the framework message of a 403', function () {
    $response = $this->getJson('/api/v1/_test/gate');

    $response->assertJsonPath('message', 'This action is unauthorized.');
});

it('hides abort() messages on 5xx when debug is off, keeping the status', function () {
    config(['app.debug' => false]);

    $r500 = $this->getJson('/api/v1/_test/abort-500');
    assertErrorShape($r500, 500, 'SERVER_ERROR');
    $r500->assertJsonPath('message', 'Server error.');
    expect($r500->getContent())->not->toContain('secret');

    $r502 = $this->getJson('/api/v1/_test/abort-502');
    assertErrorShape($r502, 502, 'SERVER_ERROR');
    $r502->assertJsonPath('message', 'Server error.');
    expect($r502->getContent())->not->toContain('secret');
});

it('renders a 503 as SERVICE_UNAVAILABLE with a fixed message', function () {
    config(['app.debug' => false]);

    $response = $this->getJson('/api/v1/_test/abort-503');

    assertErrorShape($response, 503, 'SERVICE_UNAVAILABLE');
    $response->assertJsonPath('message', 'Service unavailable.');
    expect($response->getContent())->not->toContain('secret');
});

it('maps abort(422) and unmapped 4xx codes', function () {
    assertErrorShape($this->getJson('/api/v1/_test/abort-422'), 422, 'UNPROCESSABLE_ENTITY');

    $teapot = $this->getJson('/api/v1/_test/abort-418');
    assertErrorShape($teapot, 418, 'I_M_A_TEAPOT');
    expect($teapot->getContent())->not->toContain('secret');
});

it('keeps a custom validation status', function () {
    assertErrorShape($this->getJson('/api/v1/_test/custom-validation'), 400, 'VALIDATION_FAILED');
});

it('uses the error shape for the bare /api path', function () {
    assertErrorShape($this->getJson('/api'), 404, 'NOT_FOUND');
});

it('does not report domain exceptions', function () {
    Exceptions::fake();

    $this->getJson('/api/v1/_test/domain-default')->assertStatus(409);

    Exceptions::assertNotReported(DomainException::class);
});

it('passes an HttpResponseException through unchanged', function () {
    $this->getJson('/api/v1/_test/http-response')
        ->assertStatus(202)
        ->assertExactJson(['custom' => true]);
});

it('keeps the Allow header on a 405', function () {
    $this->postJson('/api/v1/health')->assertHeader('Allow');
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
