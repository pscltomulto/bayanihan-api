<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

/**
 * Assert a response uses the API error envelope: {message, code, errors}.
 */
function assertErrorShape(TestResponse $response, int $status, string $code): void
{
    $response->assertStatus($status);
    $body = $response->json();
    expect($body)->toHaveKeys(['message', 'code', 'errors'])
        ->and($body['message'])->toBeString()
        ->and($body['code'])->toBe($code)
        ->and($body['code'])->toMatch('/^[A-Z][A-Z0-9_]*$/');
}
